"""Follow close blockers to scoped ledger and journal evidence."""

import os
import sys
from pathlib import Path

from playwright.sync_api import expect, sync_playwright


origin = os.environ["ERP_HTTP_URL"]
review = origin + os.environ["ERP_BROWSER_FISCAL_PAGE"]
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
        page.goto(review)
        pending = page.get_by_role("region", name="关期待处理事项")
        ar = pending.get_by_role("link", name="往来余额与总账不符 · 应收")
        expect(ar).to_be_in_viewport()
        assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
        pending.screenshot(path=evidence / f"close-blockers-{width}.png")

        ar.press("Enter")
        expect(page).to_have_url(origin + os.environ["ERP_BROWSER_AR_LEDGER"])
        expect(page.get_by_text("AR · 应收账款")).to_be_visible()
        expect(page.get_by_text("CNY", exact=True)).to_be_visible()
        account_rows = page.get_by_role("region", name="凭证列表")
        entry = account_rows.get_by_role("row").filter(has_text="Synthetic close discrepancy")
        entry.get_by_role("link").press("Enter")
        expect(page).to_have_url(origin + os.environ["ERP_BROWSER_BLOCKED_JOURNAL"])
        expect(page.get_by_role("region", name="借贷分录").get_by_text("AR", exact=True)).to_be_visible()

        page.goto(review)
        pending.get_by_role("link", name="凭证借贷失衡", exact=False).press("Enter")
        expect(page).to_have_url(origin + os.environ["ERP_BROWSER_BLOCKED_JOURNAL"])
        page.goto(review)
        pending.get_by_role("link", name="在制子账与总账不符").press("Enter")
        expect(page).to_have_url(origin + os.environ["ERP_BROWSER_WIP_LEDGER"])
        expect(page.get_by_text("WIP · 在制品")).to_be_visible()

        page.goto(review)
        pending.get_by_role("link", name="跨法人出入账未配对 · TRANSFER-HTTP").press("Enter")
        expect(page).to_have_url(origin + os.environ["ERP_BROWSER_TRANSFER_PAGE"])
        page.get_by_role("link", name="本方调拨凭证", exact=False).press("Enter")
        expect(page).to_have_url(origin + os.environ["ERP_BROWSER_TRANSFER_JOURNAL"])
        expect(page.get_by_role("region", name="借贷分录").get_by_text("DUE_FROM", exact=True)).to_be_visible()
        page.screenshot(path=evidence / f"close-transfer-voucher-{width}.png")
        page.close()
    browser.close()

print("FR-08 browser: keyboard follows monthly close blockers to the scoped account and exact transfer or journal.")
