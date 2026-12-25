"""
Invoice expiration service - batch-expire pending invoices.

Called by background task (invoice_expirer.py) every 60 seconds.

Race condition protection:
    NOT EXISTS (payments with detected/confirmed) ensures that if the
    detection engine processes a payment in the same second as expiry,
    the invoice won't be incorrectly expired.

    - Detection runs first -> marks paid -> expiration skips (NOT EXISTS)
    - Expiration runs first -> marks expired -> detection finds expired -> marks late_paid

Expired invoices dispatch invoice.expired webhooks after the atomic status update.
"""

import logging
from datetime import datetime, timezone

from sqlalchemy import and_, exists, or_, select, update
from sqlalchemy.ext.asyncio import AsyncSession

from app.db.models import (
    AuditLog,
    Invoice,
    InvoiceStatus,
    Merchant,
    Payment,
    PaymentStatus,
)
from app.services.webhook_service import webhook_service

logger = logging.getLogger(__name__)


class ExpirationService:
    """Batch-expire pending invoices past their expires_at timestamp."""

    async def expire_pending_invoices(self, db: AsyncSession) -> list[str]:
        """Find and expire all pending invoices that are past due.

        Uses a single UPDATE ... WHERE query with NOT EXISTS subquery
        for atomicity and race condition safety.

        Returns:
            List of expired invoice ID strings (for logging).
        """
        now = datetime.now(timezone.utc)

        has_active_payment = exists().where(
            and_(
                Payment.invoice_id == Invoice.id,
                Payment.status.in_([PaymentStatus.detected, PaymentStatus.confirmed]),
            )
        )
        has_detected_payment = exists().where(
            and_(
                Payment.invoice_id == Invoice.id,
                Payment.status == PaymentStatus.detected,
            )
        )

        # Expire overdue pending invoices (no payments) and overdue partially_paid invoices (no pending mempool tx)
        stmt = (
            update(Invoice)
            .where(
                Invoice.expires_at < now,
                or_(
                    and_(Invoice.status == InvoiceStatus.pending, ~has_active_payment),
                    and_(Invoice.status == InvoiceStatus.partially_paid, ~has_detected_payment),
                ),
            )
            .values(
                status=InvoiceStatus.expired,
                updated_at=now,
            )
            .returning(Invoice.id, Invoice.merchant_id)
        )

        result = await db.execute(stmt)
        expired_rows = result.all()

        if not expired_rows:
            return []

        # Create audit log entries for each expired invoice
        for invoice_id, merchant_id in expired_rows:
            audit = AuditLog(
                merchant_id=merchant_id,
                action="invoice.expired",
                entity_type="invoice",
                entity_id=invoice_id,
                details={"expired_at": now.isoformat()},
            )
            db.add(audit)

        expired_ids_raw = [row[0] for row in expired_rows]
        invoice_stmt = (
            select(Invoice, Merchant)
            .join(Merchant, Merchant.id == Invoice.merchant_id)
            .where(Invoice.id.in_(expired_ids_raw))
        )
        for invoice, merchant in (await db.execute(invoice_stmt)).all():
            await webhook_service.dispatch_events(
                db=db,
                events=["invoice.expired"],
                merchant=merchant,
                invoice=invoice,
            )

        await db.flush()

        expired_ids = [str(invoice_id) for invoice_id in expired_ids_raw]

        logger.info(
            "Expired %d pending invoice(s): %s",
            len(expired_ids),
            ", ".join(expired_ids[:10]),  # Log max 10 IDs
        )

        return expired_ids


# Module-level instance

expiration_service = ExpirationService()
