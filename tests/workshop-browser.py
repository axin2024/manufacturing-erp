"""Read the scheduled stations and the actual subcontract material balance as production staff."""

import os
import sys
from pathlib import Path

from playwright.sync_api import expect, sync_playwright


origin = os.environ["ERP_HTTP_URL"]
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
        page.goto(origin + os.environ["ERP_BROWSER_WORK_PAGE"])
        operations = page.get_by_role("region", name="工序与产能")
        assert operations.get_by_role("columnheader").all_text_contents()[:4] == ["顺序", "工序名称", "工位", "机台"]
        rows = operations.locator("tbody tr")
        expect(rows).to_have_count(2)
        expected = [["1", "设备总装", "总装工位", "ASSEMBLY-1"], ["2", "装配后负载测试", "负载检测工位", "TEST-1"]]
        for row, values in zip(rows.all(), expected):
            assert [value.strip() for value in row.get_by_role("cell").all_text_contents()][:4] == values
        operations.screenshot(path=evidence / f"work-center-order-{width}.png")

        page.goto(origin + os.environ["ERP_BROWSER_VENDOR_WORK_PAGE"])
        page.get_by_role("link", name="关联委外加工单").press("Enter")
        expect(page).to_have_url(origin + os.environ["ERP_BROWSER_VENDOR_PAGE"])
        materials = page.get_by_role("region", name="加工方物料留存")
        assert materials.get_by_role("columnheader").all_text_contents()[:8] == [
            "投入批号", "领料", "回料", "领回差", "单位", "加工耗用", "已报损", "加工方留存",
        ]
        row = materials.locator("tbody tr")
        assert [value.strip() for value in row.get_by_role("cell").all_text_contents()][:8] == [
            "HTTP-VENDOR-STOCK", "2.5", "0.25", "2.25", "ea", "2", "0.25", "0",
        ]
        assert materials.evaluate("node => node.scrollWidth >= node.clientWidth")
        assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
        balance = row.get_by_role("cell", name="2.25", exact=True)
        balance_box = balance.bounding_box()
        materials_box = materials.bounding_box()
        assert balance_box["x"] + balance_box["width"] <= materials_box["x"] + materials_box["width"] + 1
        materials.screenshot(path=evidence / f"subcontract-balance-{width}.png")
        page.close()
    browser.close()

print("FR-06 browser: actual ordered stations, linked subcontract, and distinct sent, returned, gap and remaining quantities at both widths.")
