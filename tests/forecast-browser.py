"""Verify weekly forecast chart, tabular values and source order through Chrome."""

import os
from pathlib import Path
import sys

from playwright.sync_api import expect, sync_playwright


def run(evidence):
    origin = os.environ["ERP_HTTP_URL"]
    forecast_id = os.environ["ERP_BROWSER_FORECAST_ID"]
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(channel=os.getenv("ERP_TEST_CHROME_CHANNEL", "chrome"))
        for width in (1440, 390):
            page = browser.new_page(viewport={"width": width, "height": 850})
            page.goto(origin)
            page.get_by_label("邮箱").fill(os.environ["ERP_BROWSER_EMAIL"])
            page.get_by_label("密码").fill(os.environ["ERP_BROWSER_PASSWORD"])
            page.get_by_role("button", name="登录").press("Enter")
            page.get_by_role("navigation", name="业务模块").wait_for()
            page.goto(origin + "/?page=forecasts")
            chart = page.get_by_role("region", name="每周需求")
            demand = chart.get_by_role("link", name="2026-11-30 · MOLD · QA-RAW 预测 100 ea 已消耗 40 · 剩余 60 ea")
            expect(demand).to_be_visible()
            assert demand.locator("meter").evaluate("meter => meter.value / meter.max") == 0.4
            assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
            chart.screenshot(path=evidence / f"weekly-forecast-{width}.png")

            chart.get_by_role("link", name="按表格看数值").press("Enter")
            expect(page.locator("#forecast-values")).to_be_focused()
            row = page.locator("#forecast-values").get_by_role("row").filter(has_text="QA-RAW")
            expect(row.get_by_role("cell")).to_have_text([
                forecast_id, "MOLD", "QA-RAW", "2026-11-30", "100", "40", "60", "ea", "W48",
            ])
            demand.press("Enter")
            expect(page.get_by_role("heading", name="需求消耗明细", exact=True)).to_be_visible()
            row = page.get_by_role("region", name="当周客户订单").get_by_role("row").filter(has_text="SO-NET")
            expect(row.get_by_role("cell").last).to_have_text("40")
            row.get_by_role("link", name="SO-NET", exact=True).press("Enter")
            expect(page.get_by_role("heading", name="SO-NET", exact=True)).to_be_visible()
            page.close()
        browser.close()
    print("Weekly forecast chart and table matched 100 / 40 / 60, with keyboard access to the source order on desktop and phone.")


if __name__ == "__main__":
    run(Path(sys.argv[1]))
