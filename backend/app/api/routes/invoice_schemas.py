"""Invoice Pydantic schemas - request and response models."""

from decimal import Decimal, InvalidOperation

from pydantic import BaseModel, Field, field_validator

from app.api.routes.subscription_schemas import validate_metadata_value

RESERVED_INVOICE_METADATA_KEYS = frozenset(
    {
        "prepay",
        "periods",
        "discount_pct",
        "per_period_amount_atomic",
        "per_period_amount_xmr",
    }
)

# Request schemas


class InvoiceCreateRequest(BaseModel):
    """Create invoice request."""

    amount_xmr: str = Field(
        ...,
        description="XMR amount as string for precision (e.g. '0.5')",
        examples=["0.5", "1.25"],
    )
    description: str | None = Field(
        default=None,
        max_length=1024,
        description="Invoice description",
    )
    expires_in: int | None = Field(
        default=None,
        ge=600,
        le=86400,
        description="Seconds until expiry (600-86400, default 3600)",
    )
    metadata: dict | None = Field(
        default=None,
        description="Merchant-defined metadata (JSONB)",
    )

    @field_validator("amount_xmr")
    @classmethod
    def validate_amount_xmr(cls, value: str) -> str:
        try:
            parsed = Decimal(str(value))
        except (InvalidOperation, ValueError, TypeError) as exc:
            raise ValueError("amount_xmr must be a valid decimal string.") from exc
        if not parsed.is_finite() or parsed <= 0:
            raise ValueError("amount_xmr must be a finite positive decimal number.")
        return value

    @field_validator("metadata")
    @classmethod
    def validate_metadata(cls, value: dict | None) -> dict | None:
        if value is not None:
            validate_metadata_value(value)
            if any(isinstance(k, str) and k.lower() in RESERVED_INVOICE_METADATA_KEYS for k in value):
                raise ValueError("metadata contains reserved subscription prepay keys.")
        return value


# Response schemas


class InvoiceResponse(BaseModel):
    id: str
    merchant_id: str
    amount_xmr: str
    amount_atomic: int
    fiat_currency: str | None
    fiat_amount: str | None
    fiat_rate: str | None
    status: str
    description: str | None
    metadata: dict | None
    address: str | None
    address_index: int | None
    expires_at: str
    paid_at: str | None
    created_at: str
    updated_at: str


class PaymentSummary(BaseModel):
    """Lightweight payment info for invoice detail view."""

    id: str
    tx_hash: str
    amount_atomic: int
    amount_xmr: str
    status: str
    confirmations: int
    block_height: int | None
    detected_at: str
    confirmed_at: str | None


class InvoiceDetailResponse(InvoiceResponse):
    """Extended invoice response with payment details."""

    paid_atomic: int
    paid_xmr: str
    payments: list[PaymentSummary]


class InvoiceCursorResponse(BaseModel):
    data: list[InvoiceResponse]
    has_more: bool
