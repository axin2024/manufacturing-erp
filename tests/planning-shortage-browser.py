"""Verify the pinned material and the original sources of a net shortage."""

import os
import sys
from pathlib import Path

from playwright.sync_api import expect, sync_playwright


origin = os.environ["ERP_HTTP_URL"]
evidence = Path(sys.argv[1])
with sync_playwright() as playwright:
    browser = playwright.chromium.launch(channel=os.getenv("ERP_TEST_CHROME_CHANNEL", "chrome"))
    for width in (1440, 390):
        page = browser.new_page(viewport={"width": width, "height": 850})
        page.goto(origin)
        page.get_by_label("邮箱").fill(os.environ["ERP_BROWSER_EMAIL"])
        page.get_by_label("密码").fill(os.environ["ERP_BROWSER_PASSWORD"])
        page.get_by_role("button", name="登录").press("Enter")
        page.get_by_role("navigation", name="业务模块").wait_for()
        page.goto(origin + os.environ["ERP_BROWSER_MRP_PAGE"])
        table = page.get_by_role("region", name="净需求与建议")
        row = table.get_by_role("row").filter(has=page.get_by_role("cell", name="PIN", exact=True))
        material = row.get_by_role("cell", name="PIN", exact=True)
        shortage = row.get_by_role("link", name="100", exact=True)
        assert material.evaluate("cell => getComputedStyle(cell).position") == "sticky"
        before = material.bounding_box()["x"]
        start = table.evaluate("container => container.scrollLeft")
        shortage.focus()
        if width == 390:
            assert table.evaluate("container => container.scrollLeft") > start, "Keyboard focus should scroll to the shortage"
            assert abs(material.bounding_box()["x"] - before) <= 1, "The material cell moved during horizontal scrolling"
            assert shortage.bounding_box()["x"] >= before + material.bounding_box()["width"]
        table.screenshot(path=evidence / f"net-requirements-{width}.png")

        shortage.press("Enter")
        trace = page.get_by_role("region", name="PIN · 净缺口 100 件")
        expect(trace.get_by_role("link", name="SO-DEVICE-100")).to_be_visible()
        sources = page.get_by_role("region", name="供需关联详情")
        expect(sources.get_by_role("row").filter(has_text="PIN-OPEN-70").get_by_role("cell", name="70", exact=True)).to_be_visible()
        expect(sources.get_by_role("row").filter(has_text="PO-INCOMING-30").get_by_role("cell", name="30", exact=True)).to_be_visible()
        assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
        page.screenshot(path=evidence / f"shortage-sources-{width}.png")
        trace.get_by_role("link", name="返回原需求行").press("Enter")
        assert page.evaluate("location.hash.substring(1)") == row.get_attribute("id")
        expect(row).to_be_focused()
        page.close()
    browser.close()

print("FR-04 browser: pinned material, chosen shortage, source documents, and keyboard return verified.")
