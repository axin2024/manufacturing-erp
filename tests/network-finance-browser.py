"""Verify the reopened intercompany pair in the restored MySQL fixture."""

import json
import os
from pathlib import Path
import sys
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright


def run(origin, manifest, evidence):
    pair = json.loads((evidence / "result.json").read_text(encoding="utf-8-sig"))["retry"]["finance"]
    assert (pair["ar_minor"], pair["remaining_minor"], pair["ap_minor"]) == (80000, 2000, 78000)
    assert pair["pair_id"] == manifest["shipment"] and pair["currency"] == "CNY"
    period = "since=2027-01-01&through=2027-01-31"
    with sync_playwright() as pw:
        browser = pw.chromium.launch(channel=os.getenv("ERP_TEST_CHROME_CHANNEL", "chrome"))
        for width in (1440, 390):
            page = browser.new_page(viewport={"width": width, "height": 850})
            page.goto(origin)
            page.get_by_label("邮箱").fill(manifest["email"])
            page.get_by_label("密码").fill("Network warehouse recovery fixture!")
            page.get_by_role("button", name="登录").press("Enter")
            page.get_by_role("navigation", name="业务模块").wait_for()
            page.goto(f"{origin}/?page=eliminations&{period}")
            summary = page.get_by_role("region", name="分币种抵销汇总")
            expect(summary.get_by_role("columnheader")).to_have_text(["本位币", "累计应收", "未配平金额合计", "累计应付", "按交易配对"])
            expect(summary.get_by_role("cell")).to_have_text(["CNY", "800.00", "20.00", "780.00", "780.00"])
            table = page.get_by_role("region", name="内部交易")
            assert table.get_by_role("columnheader").all_text_contents()[:5] == ["交易编号", "币种", "截至期末应收", "单边差额", "截至期末应付"]
            table.get_by_role("link", name=str(pair["pair_id"]), exact=True).press("Enter")
            assert parse_qs(urlsplit(page.url).query) == {"page": ["eliminations"], "id": [str(pair["pair_id"])],
                                                          "since": ["2027-01-01"], "through": ["2027-01-31"]}
            details = page.locator("dl.record")
            expect(details.locator("dt")).to_have_text(["截至期末应收", "单边差额", "截至期末应付", "交易编号"])
            expect(details.locator("dd")).to_have_text(["CNY 800.00", "CNY 20.00", "CNY 780.00", f"#{pair['pair_id']}"])
            expect(page.get_by_role("region", name="对应收货批").get_by_role("cell", name="GR-078", exact=True)).to_be_visible()
            expect(page.get_by_role("cell", name="DUE_FROM", exact=True)).to_be_visible()
            expect(page.get_by_role("cell", name="DUE_TO", exact=True)).to_be_visible()
            assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
            details.screenshot(path=evidence / f"elimination-pair-{width}.png")
            page.context.close()
        browser.close()
    print("Intercompany pair: CNY 800.00 receivable, 780.00 payable and 20.00 open; keyboard drill-down reaches both posted journals.")


if __name__ == "__main__":
    run(os.environ["ERP_HTTP_URL"], json.loads(Path(sys.argv[1]).read_text(encoding="utf-8")), Path(sys.argv[2]))
