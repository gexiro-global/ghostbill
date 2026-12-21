from __future__ import annotations

import re


def test_top_level_imports() -> None:
    import ghostbill

    assert hasattr(ghostbill, "GhostBill")
    assert hasattr(ghostbill, "AsyncGhostBill")
    assert hasattr(ghostbill, "GhostBillError")
    assert hasattr(ghostbill, "webhooks")
    assert hasattr(ghostbill, "__version__")


def test_version_string() -> None:
    import ghostbill
    from ghostbill import __version__
    from ghostbill._version import __version__ as raw_version

    assert re.fullmatch(r"\d+\.\d+\.\d+(?:[.-][0-9A-Za-z.]+)?", __version__)
    assert __version__ == raw_version
    assert __version__ == ghostbill.__version__


def test_events_module_importable() -> None:
    import ghostbill.events as events

    assert len(events.ALL_EVENTS) == 22


def test_events_not_reexported_at_package_root() -> None:
    import ghostbill

    assert not hasattr(ghostbill, "INVOICE_PAID")
