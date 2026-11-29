"""Verify the sales commitment for a partly dispatched order in the workbench."""

import os
from pathlib import Path
import sys

from playwright.sync_api import expect, sync_playwright


def run(evidence):
    origin = os.environ["ERP_HTTP_URL"]
    order = origin + "/?page=sales&id=" + os.environ["ERP_BROWSER_ORDER_ID"]
    demand = os.environ["ERP_BROWSER_DEMAND_ID"]
    with sync_playwright() as pw:
        browser = pw.chromium.launch(channel=os.getenv("ERP_TEST_CHROME_CHANNEL", "chrome"))
        for width in (1440, 390):
            page = browser.new_page(viewport={"width": width, "height": 850})
            page.goto(origin)
            page.get_by_label("邮箱").fill(os.environ["ERP_BROWSER_EMAIL"])
            page.get_by_label("密码").fill(os.environ["ERP_BROWSER_PASSWORD"])
            page.get_by_role("button", name="登录").press("Enter")
            page.get_by_role("navigation", name="业务模块").wait_for()
            page.goto(order)
            planned = page.get_by_role("region", name="交货计划")
            planned.get_by_role("link", name=demand, exact=True).press("Enter")
            details = page.locator("main dl.record")
            expect(details.locator("dt").nth(3)).to_have_text("未交量")
            for index, text in enumerate(("SO-HTTP-OUTBOUND · 第 1 行 / 第 1 批", "2 ea", "1 ea", "1 ea")):
                expect(details.locator("dd").nth(index)).to_have_text(text)
            assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
            details.screenshot(path=evidence / f"sales-commitment-{width}.png")
            page.get_by_role("link", name="查看来源订单 SO-HTTP-OUTBOUND", exact=True).press("Enter")
            expect(page).to_have_url(order)
            expect(planned.get_by_role("link", name=demand, exact=True)).to_be_visible()
            page.close()
        browser.close()
    print("FR-02 browser: source order and partial dispatch quantities match on desktop and phone.")


if __name__ == "__main__":
    run(Path(sys.argv[1]))
