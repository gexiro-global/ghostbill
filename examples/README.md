# GhostBill Merchant Examples

Runnable integration templates built against `ghostbill-python 0.2.0`.

## Install SDK

Install from a GitHub Release wheel or directly from the repository:

```bash
pip install https://github.com/gexiro-global/ghostbill/releases/download/sdk-v0.2.0/ghostbill-0.2.0-py3-none-any.whl
# Or from a local checkout:
pip install -e ./ghostbill-python
```

## 1. Invoice, Subscription & Local Webhook Check

```bash
export GHOSTBILL_BASE_URL="http://127.0.0.1:8013"
export GHOSTBILL_API_KEY="gb_test_..."
python examples/merchant_quickstart.py
```

## 2. FastAPI Webhook Receiver (`v2` HMAC-SHA256)

```bash
pip install fastapi uvicorn
export GHOSTBILL_WEBHOOK_SECRET="whsec_..."
uvicorn fastapi_webhook_receiver:app --app-dir examples --host 127.0.0.1 --port 8080
```

Handled safety guarantees:
- Verifies `X-GhostBill-Signature` (`{timestamp}.{delivery_id}.{raw_body}`) in constant time using the raw request bytes
- Enforces `tolerance_seconds=300` replay protection
- Deduplicates retries via `X-GhostBill-Delivery-Id`
- Handles both fulfillment (`invoice.paid`, `invoice.overpaid`) and automatic chain reorganization revocation (`invoice.reverted`, `payment.orphaned`)

## 3. Node.js Webhook Receiver (`@gexiro/ghostbill 0.1.0`)

```bash
npm install https://github.com/gexiro-global/ghostbill/releases/download/node-sdk-v0.1.0/gexiro-ghostbill-0.1.0.tgz
export GHOSTBILL_WEBHOOK_SECRET="whsec_..."
node examples/node_webhook_receiver.mjs
```

Zero third-party dependencies (`node:http` + `@gexiro/ghostbill`): buffers raw bytes directly from the stream, verifies `X-GhostBill-Signature` (`v2`) in constant time with replay tolerance (`300s`), and deduplicates repeated deliveries by `X-GhostBill-Delivery-Id`.
