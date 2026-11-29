"""Verify quality decisions, deliverable balance and bidirectional rework evidence."""

import os
import sys
from pathlib import Path

from playwright.sync_api import expect, sync_playwright


origin = os.environ["ERP_HTTP_URL"]
inspection_url = origin + os.environ["ERP_BROWSER_QUALITY_PAGE"]
evidence = Path(sys.argv[1])
evidence.mkdir(exist_ok=True, parents=True)
with sync_playwright() as playwright:
    browser = playwright.chromium.launch(channel=os.getenv("ERP_TEST_CHROME_CHANNEL", "chrome"))
    for width in (1440, 390):
        page = browser.new_page(viewport={"width": width, "height": 850})
        page.goto(origin)
        page.get_by_label("邮箱").fill(os.environ["ERP_BROWSER_EMAIL"])
        page.get_by_label("密码").fill(os.environ["ERP_BROWSER_PASSWORD"])
        page.get_by_role("button", name="登录").press("Enter")
        page.get_by_role("navigation", name="业务模块").wait_for()
        summary = page.get_by_role("region", name="检验与可交库存")

        page.goto(origin + os.environ["ERP_BROWSER_PARTIAL_QUALITY_PAGE"])
        expect(summary.get_by_text("部分完成 · 累计放行 1 ea", exact=True)).to_be_visible()
        expect(summary.get_by_text("1 ea", exact=True)).to_be_visible()
        page.goto(inspection_url)
        assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
        expect(summary.get_by_text("已完成 · 累计放行 98 台", exact=True)).to_be_visible()
        expect(summary.get_by_text("0 台", exact=True)).to_be_visible()
        fields = summary.locator("dl > div")
        left, right = [field.bounding_box() for field in fields.all()]
        assert left["x"] < right["x"] and left["y"] == right["y"]
        summary.screenshot(path=evidence / f"quality-deliverable-{width}.png")

        decisions = page.get_by_role("region", name="判定记录")
        row = decisions.locator("tbody tr").filter(has_text="98 台检验合格，2 台定位调整后复检。")
        anchor = row.get_attribute("id")
        row.get_by_role("link").press("Enter")
        expect(page).to_have_url(origin + os.environ["ERP_BROWSER_REWORK_PAGE"])
        expect(page.get_by_role("link", name="原生产工单")).to_be_visible()
        page.get_by_role("link", name="原检验判定").press("Enter")
        expect(page).to_have_url(inspection_url + "#" + anchor)
        expect(row).to_be_focused()
        decisions.screenshot(path=evidence / f"quality-rework-trace-{width}.png")
        page.close()
    browser.close()

print("FR-07 browser: actual physical deliverable quantities, completed and partial inspection, and keyboard return to the exact rework decision.")
