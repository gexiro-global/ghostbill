"""Subscription grace period checks and payment hook.

Extracted from subscription_service.py for maintainability.

Grace logic:
    soft (3d default): active -> past_due
    hard (7d default): past_due -> expired
    recovery: past_due with paid invoice -> active

Fires subscription.expired event on hard grace.
Logs renewal events (grace_soft, grace_hard, grace_recovered).
Detects prepay invoices and delegates to subscription_prepay.
"""

import logging
import uuid
from datetime import datetime, timezone

from sqlalchemy import func, select, text
from sqlalchemy.ext.asyncio import AsyncSession
from sqlalchemy.orm import aliased

from app.db.models import (
    Invoice,
    InvoiceStatus,
    Subscription,
    SubscriptionPayment,
    SubscriptionStatus,
)
from app.services.subscription_exceptions import transition_subscription_status
from app.services.subscription_renewal import log_renewal_event

logger = logging.getLogger(__name__)


async def handle_subscription_payment(
    db: AsyncSession,
    invoice_id: uuid.UUID,
) -> None:
    """Called when invoice transitions to paid/overpaid/late_paid.

    Detects prepay invoices and records per-period subscription_payments.
    Otherwise recovers subscription from past_due -> active if applicable.
    """
    # Check if this is a prepay invoice
    invoice_stmt = select(Invoice).where(Invoice.id == invoice_id)
    invoice = (await db.execute(invoice_stmt)).scalar_one_or_none()
    if invoice is None:
        return

    meta = invoice.metadata_json or {}
    if meta.get("prepay") is True:
        sub_id_str = meta.get("subscription_id")
        if not sub_id_str:
            return
        try:
            sub_uuid = uuid.UUID(str(sub_id_str))
        except (ValueError, TypeError, AttributeError):
            logger.warning("Ignoring prepay metadata with invalid subscription_id on invoice %s", invoice.id)
            return

        sub_stmt = (
            select(Subscription)
            .where(
                Subscription.id == sub_uuid,
                Subscription.merchant_id == invoice.merchant_id,
            )
            .with_for_update()
        )
        sub = (await db.execute(sub_stmt)).scalar_one_or_none()
        if sub is None or sub.prepay_invoice_id != invoice.id:
            logger.warning(
                "Rejected unlinked or cross-tenant prepay invoice %s for subscription %s",
                invoice.id,
                sub_uuid,
            )
            return

        from app.services.subscription_prepay import (
            MAX_PREPAY_PERIODS,
            _calculate_prepay_amount,
            handle_prepay_payment,
        )

        periods = meta.get("periods")
        discount_pct = meta.get("discount_pct", 0)
        if isinstance(periods, bool) or not isinstance(periods, int) or periods < 1 or periods > MAX_PREPAY_PERIODS:
            logger.warning("Rejected invalid prepay periods=%r on invoice %s", periods, invoice.id)
            return
        if isinstance(discount_pct, bool) or not isinstance(discount_pct, int) or discount_pct < 0 or discount_pct > 99:
            logger.warning("Rejected invalid prepay discount_pct=%r on invoice %s", discount_pct, invoice.id)
            return

        _, expected_atomic = _calculate_prepay_amount(sub.amount_xmr, periods, discount_pct)
        if invoice.amount_atomic < expected_atomic:
            logger.warning(
                "Rejected under-quoted prepay invoice %s (%d < %d)",
                invoice.id,
                invoice.amount_atomic,
                expected_atomic,
            )
            return

        try:
            fulfilled = await handle_prepay_payment(db, invoice, sub)
        except Exception:
            if sub.prepay_invoice_id == invoice.id:
                sub.prepay_invoice_id = None
                await db.flush()
            raise

        if sub.prepay_invoice_id == invoice.id and invoice.status in (
            InvoiceStatus.paid,
            InvoiceStatus.overpaid,
            InvoiceStatus.late_paid,
        ):
            sub.prepay_invoice_id = None
            await db.flush()

        if fulfilled:
            try:
                from app.services.webhook_service import webhook_service

                await webhook_service.dispatch_subscription_event(
                    db=db,
                    event_type="subscription.prepaid",
                    subscription=sub,
                    invoice_id=invoice_id,
                )
            except Exception as exc:
                logger.warning("Failed to fire subscription.prepaid for %s: %s", sub.id, exc)
        return

    # Standard flow: check subscription_payments for this invoice
    sp_stmt = select(SubscriptionPayment).where(SubscriptionPayment.invoice_id == invoice_id)
    sp = (await db.execute(sp_stmt)).scalar_one_or_none()
    if sp is None:
        return

    sub_stmt = select(Subscription).where(Subscription.id == sp.subscription_id).with_for_update()
    sub = (await db.execute(sub_stmt)).scalar_one_or_none()
    if sub is None:
        return

    if sub.status == SubscriptionStatus.past_due:
        transition_subscription_status(sub, SubscriptionStatus.active)
        logger.info("Subscription %s: past_due -> active (invoice %s paid)", sub.id, invoice_id)

    await db.flush()


async def check_grace_periods(db: AsyncSession) -> dict[str, int]:
    """Check all subscriptions for grace period violations.

    Returns dict: {soft, hard, recovered}.
    Logs renewal events for each transition.
    """
    now = datetime.now(timezone.utc)
    counts = {"soft": 0, "hard": 0, "recovered": 0}

    sp_latest = aliased(SubscriptionPayment)
    latest_period_sq = (
        select(func.max(sp_latest.period_start))
        .where(sp_latest.subscription_id == Subscription.id)
        .correlate(Subscription)
        .scalar_subquery()
    )

    # Soft grace: active -> past_due (latest billing period only)
    soft_stmt = (
        select(Subscription)
        .join(SubscriptionPayment, SubscriptionPayment.subscription_id == Subscription.id)
        .join(Invoice, SubscriptionPayment.invoice_id == Invoice.id)
        .where(
            Subscription.status == SubscriptionStatus.active,
            SubscriptionPayment.period_start == latest_period_sq,
            Invoice.status.in_([InvoiceStatus.pending, InvoiceStatus.partially_paid, InvoiceStatus.expired]),
            SubscriptionPayment.period_start + text("make_interval(days => subscriptions.grace_days_soft)") < now,
        )
        .group_by(Subscription.id)
    )
    for sub in (await db.execute(soft_stmt)).scalars().all():
        transition_subscription_status(sub, SubscriptionStatus.past_due)
        counts["soft"] += 1
        logger.info("Subscription %s -> past_due (soft grace)", sub.id)
        # Log renewal event
        await log_renewal_event(db, sub.id, "grace_soft")

    # Hard grace: past_due -> expired (latest billing period only)
    hard_stmt = (
        select(Subscription)
        .join(SubscriptionPayment, SubscriptionPayment.subscription_id == Subscription.id)
        .join(Invoice, SubscriptionPayment.invoice_id == Invoice.id)
        .where(
            Subscription.status == SubscriptionStatus.past_due,
            SubscriptionPayment.period_start == latest_period_sq,
            Invoice.status.in_([InvoiceStatus.pending, InvoiceStatus.partially_paid, InvoiceStatus.expired]),
            SubscriptionPayment.period_start + text("make_interval(days => subscriptions.grace_days_hard)") < now,
            Invoice.expires_at <= now,
        )
        .group_by(Subscription.id)
    )
    for sub in (await db.execute(hard_stmt)).scalars().all():
        transition_subscription_status(sub, SubscriptionStatus.expired)
        counts["hard"] += 1
        logger.info("Subscription %s -> expired (hard grace)", sub.id)
        # Log renewal event
        await log_renewal_event(db, sub.id, "grace_hard")
        # Fire subscription.expired event
        try:
            from app.services.webhook_service import webhook_service

            await webhook_service.dispatch_subscription_event(
                db=db,
                event_type="subscription.expired",
                subscription=sub,
                reason="hard_grace_exceeded",
            )
        except Exception as exc:
            logger.warning("Failed to fire subscription.expired for %s: %s", sub.id, exc)

    # Recovery: past_due with latest period invoice paid -> active
    recovery_stmt = (
        select(Subscription)
        .join(SubscriptionPayment, SubscriptionPayment.subscription_id == Subscription.id)
        .join(Invoice, SubscriptionPayment.invoice_id == Invoice.id)
        .where(
            Subscription.status == SubscriptionStatus.past_due,
            SubscriptionPayment.period_start == latest_period_sq,
            Invoice.status.in_(
                [
                    InvoiceStatus.paid,
                    InvoiceStatus.overpaid,
                    InvoiceStatus.late_paid,
                ]
            ),
        )
        .group_by(Subscription.id)
    )
    for sub in (await db.execute(recovery_stmt)).scalars().all():
        transition_subscription_status(sub, SubscriptionStatus.active)
        counts["recovered"] += 1
        logger.info("Subscription %s -> active (recovery)", sub.id)
        # Log renewal event
        await log_renewal_event(db, sub.id, "grace_recovered")

    if any(counts.values()):
        await db.flush()

    return counts
