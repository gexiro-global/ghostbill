# GhostBill Deployment

GhostBill is published for production self-hosting (General Availability; see [GitHub Releases](https://github.com/gexiro-global/ghostbill/releases/latest) for release tags).

For safety, this public repository documents the CI/test path first. Production deployment requires careful handling of wallet files, Monero node configuration, secrets, backups, and network exposure.

## Verify a clean checkout

```bash
git clone https://github.com/gexiro-global/ghostbill.git
cd ghostbill
cp .env.test.example .env.test
./scripts/ci-test.sh
```

## Pre-built Container Image (GHCR + SLSA Provenance)

Signed multi-architecture container images (`linux/amd64` and `linux/arm64`) with an attached OCI SBOM and SLSA Build Provenance attestation are published to GitHub Container Registry:

```bash
docker pull ghcr.io/gexiro-global/ghostbill:latest
gh attestation verify oci://ghcr.io/gexiro-global/ghostbill:latest --owner gexiro-global
```

## Production notes

- Do not reuse CI secrets in production
- Generate all secrets on the target server (`openssl rand -hex 32`)
- Keep spend keys off the GhostBill server (view-only wallet only)
- Back up wallet recovery material offline
- Verify all network exposure before accepting real payments
- Configure Tor hidden services or reverse proxy as needed

Detailed production deployment documentation will be published alongside [docs/UPGRADE.md](UPGRADE.md) and [docs/clearnet-setup.md](clearnet-setup.md).
