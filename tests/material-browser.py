"""Check material ownership, unit conversion editing, and readback in the workbench."""

import os
from pathlib import Path
import sys

from playwright.sync_api import expect, sync_playwright


def run(evidence):
    origin = os.environ["ERP_HTTP_URL"]
    material = origin + os.environ["ERP_BROWSER_MATERIAL"]
    date = os.environ["ERP_BROWSER_EFFECTIVE_ON"]

    with sync_playwright() as pw:
        browser = pw.chromium.launch(channel=os.getenv("ERP_TEST_CHROME_CHANNEL", "chrome"))
        for width in (1440, 390):
            page = browser.new_page(viewport={"width": width, "height": 850})
            page.goto(origin)
            page.get_by_label("邮箱").fill(os.environ["ERP_BROWSER_EMAIL"])
            page.get_by_label("密码").fill(os.environ["ERP_BROWSER_PASSWORD"])
            page.get_by_role("button", name="登录").press("Enter")
            page.get_by_role("navigation", name="业务模块").wait_for()
            page.goto(material)
            header = page.locator(".page-head")
            expect(header.get_by_role("heading", name="SET-PART", exact=False)).to_be_visible()
            expect(header.locator("dl dt")).to_have_text(["基础单位", "归属工厂"])
            expect(header.locator("dl dd")).to_have_text(["ea", "CELL-A · Assembly factory、CELL-B · Packing factory"])
            header.screenshot(path=evidence / f"material-header-{width}.png")

            editor = page.locator(".related-editor")
            editor.locator("summary").press("Enter")
            factor = editor.get_by_label("每交易单位折合基础单位数量")
            expect(factor).to_be_visible()
            table = editor.get_by_role("region", name="已发布单位换算")
            expect(table.get_by_role("cell", name="1 box = 5 ea", exact=True)).to_be_visible()
            expect(table.get_by_role("cell", name="1 box = 6 ea", exact=True)).to_be_visible()
            position = editor.evaluate("node => Array.from(node.children, child => child.getBoundingClientRect().toJSON())")
            assert (position[1]["x"] > position[0]["x"]) == (width == 1440)
            assert (position[1]["y"] > position[0]["y"]) == (width == 390)
            assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
            editor.screenshot(path=evidence / f"material-conversion-{width}.png")

            if width == 390:
                editor.get_by_label("交易单位", exact=True).fill("carton")
                editor.get_by_label("生效日", exact=True).fill(date)
                factor.fill("12.5")
                editor.get_by_role("button", name="提交").press("Enter")
                expect(page.get_by_role("status").filter(has_text="换算版本已发布")).to_be_visible()
                page.reload()
                expect(page.get_by_role("cell", name="1 carton = 12.5 ea", exact=True)).to_be_visible()
                expect(page.get_by_role("cell", name="1 box = 5 ea", exact=True)).to_be_visible()
            page.close()
        browser.close()
    print("FR-01 browser: base unit and mapped factories in the material header, with versioned conversions beside the editor on desktop and below it on phone.")


if __name__ == "__main__":
    run(Path(sys.argv[1]))
