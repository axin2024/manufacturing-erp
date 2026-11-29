"""Verify posted receipt values through the warehouse workbench."""

import os
from pathlib import Path
import sys

from playwright.sync_api import expect, sync_playwright


def run(evidence):
    origin = os.environ["ERP_HTTP_URL"]
    order = origin + "/?page=purchases&id=" + os.environ["ERP_BROWSER_ORDER_ID"]
    expected_batches = (("RAW-VENDOR", "HTTP-LOT-A", "1.125 ea"), ("DOCK-2", "HTTP-LOT-B", "2.375 ea"))
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(channel=os.getenv("ERP_TEST_CHROME_CHANNEL", "chrome"))
        for width in (1440, 390):
            page = browser.new_page(viewport={"width": width, "height": 850})
            page.goto(origin)
            page.get_by_label("邮箱").fill(os.environ["ERP_BROWSER_EMAIL"])
            page.get_by_label("密码").fill(os.environ["ERP_BROWSER_PASSWORD"])
            page.get_by_role("button", name="登录").press("Enter")
            page.get_by_role("navigation", name="业务模块").wait_for()
            page.goto(order)
            page.get_by_role("link", name="RC-HTTP", exact=True).press("Enter")
            expect(page.get_by_role("heading", name="RC-HTTP", exact=True)).to_be_visible()
            details = page.get_by_role("region", name="收货与检验")
            expect(details.get_by_role("columnheader").nth(0)).to_have_text("收货库位")
            expect(details.get_by_role("columnheader").nth(1)).to_have_text("批次")
            expect(details.get_by_role("columnheader").nth(2)).to_have_text("实收数量")
            details.scroll_into_view_if_needed()
            rows = details.locator("tbody tr")
            expect(rows).to_have_count(2)
            visible_bounds = details.bounding_box()
            for row_index, expected_batch in enumerate(expected_batches):
                for cell_index, value in enumerate(expected_batch):
                    cell = rows.nth(row_index).get_by_role("cell").nth(cell_index)
                    expect(cell).to_have_text(value)
                    bounds = cell.bounding_box()
                    assert bounds["x"] + bounds["width"] <= visible_bounds["x"] + visible_bounds["width"] + 1
            assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
            details.screenshot(path=evidence / f"purchase-receipt-{width}.png")
            page.get_by_role("link", name="查看采购订单", exact=True).press("Enter")
            expect(page).to_have_url(order)
            page.close()
        browser.close()
    print("FR-05 browser: both posted locations, lots, and exact quantities fit on desktop and phone.")


if __name__ == "__main__":
    run(Path(sys.argv[1]))
