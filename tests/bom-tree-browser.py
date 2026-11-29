"""Verify keyboard expansion and pinned effective dates in the BOM tree."""

import os
from pathlib import Path
import sys

from playwright.sync_api import expect, sync_playwright


def run(evidence):
    origin = os.environ["ERP_HTTP_URL"]
    engineering = origin + os.environ["ERP_BROWSER_BOM_ENGINEERING"]
    effective = os.environ["ERP_BROWSER_BOM_DATE"]
    next_date = os.environ["ERP_BROWSER_BOM_NEXT_DATE"]
    root_id = os.environ["ERP_BROWSER_BOM_ROOT"]
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(channel=os.getenv("ERP_TEST_CHROME_CHANNEL", "chrome"))
        for width in (1440, 390):
            page = browser.new_page(viewport={"width": width, "height": 850})
            page.goto(origin)
            page.get_by_label("邮箱").fill(os.environ["ERP_BROWSER_EMAIL"])
            page.get_by_label("密码").fill(os.environ["ERP_BROWSER_PASSWORD"])
            page.get_by_role("button", name="登录").press("Enter")
            page.get_by_role("navigation", name="业务模块").wait_for()
            for selected, leaf, amount in ((effective, "OLD", "1.25 ea"), (next_date, "NEXT", "1.75 ea")):
                page.goto(engineering + "&on=" + selected)
                page.get_by_role("link", name="查看生效BOM", exact=True).press("Enter")
                expect(page.get_by_role("heading", name=f"BOM #{root_id}", exact=True)).to_be_visible()
                tree = page.get_by_role("region", name="BOM 物料树")
                expect(tree.get_by_text(f"版本 #{root_id} · 生效日 {effective} · 展开基准日 {selected}")).to_be_visible()
                assembly = tree.locator("summary").filter(has_text="TREE-ASSEMBLY")
                pack = tree.locator("summary").filter(has_text="TREE-PACK")
                expect(pack).to_have_count(0)
                assembly.press("Enter")
                expect(pack).to_be_visible()
                expect(tree.get_by_text(f"TREE-{leaf}", exact=False)).to_have_count(0)
                pack.press("Enter")
                expect(tree.get_by_text(f"TREE-{leaf}", exact=False)).to_be_visible()
                expect(tree.get_by_text(amount, exact=True)).to_be_visible()
                assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
                tree.screenshot(path=evidence / f"bom-tree-{leaf.lower()}-{width}.png")
                pack.press("Enter")
                expect(tree.get_by_text(f"TREE-{leaf}", exact=False)).to_be_hidden()
            page.close()
        browser.close()
    print("FR-03 browser: nested BOM branch, exact effective dates and historical quantities verified on desktop and phone.")


if __name__ == "__main__":
    run(Path(sys.argv[1]))
