"""Read the published schedule and exercise drag validation against a disposable ERP."""

import json
import os
import sys
from pathlib import Path
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright


origin = os.environ["ERP_HTTP_URL"]
assert urlsplit(origin).hostname in {"127.0.0.1", "localhost", "::1"}
data = json.loads(Path(sys.argv[1]).read_text(encoding="utf-8"))
site = data["site"]
with sync_playwright() as playwright:
    browser = playwright.chromium.launch(channel=os.getenv("ERP_TEST_CHROME_CHANNEL", "chrome"))
    for width in (1440, 390):
        page = browser.new_page(viewport={"width": width, "height": 850})
        page.goto(origin)
        page.get_by_label("邮箱").fill(data["email"])
        page.get_by_label("密码").fill(data["password"])
        page.get_by_role("button", name="登录").click()
        menu = page.get_by_role("navigation", name="业务模块")
        expect(menu.get_by_role("link", name="有限产能排程")).to_be_visible()
        page.goto(f"{origin}/?page=finite-schedule&id={data['plan']}&site={site}")
        gantt = page.get_by_role("region", name="设备甘特图")
        expect(gantt.get_by_text("WO-FINITE-1 · B 07-15 11:00 → 07-15 13:30")).to_be_visible()
        row = page.get_by_role("row").filter(has=page.get_by_role("link", name="WO-FINITE-1 · B", exact=True))
        expect(row).to_contain_text("07-15 12:00")
        expect(row.get_by_role("cell", name="60", exact=True)).to_be_visible()
        assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
        page.get_by_role("link", name="查看车间生效派工").click()
        row = page.get_by_role("row").filter(has=page.get_by_role("link", name="WO-FINITE-1 · B", exact=True))
        expect(row).to_contain_text("已完工")
        expect(row.get_by_role("cell", name="0.9", exact=True)).to_be_visible()
        expect(row.get_by_role("cell", name="0.1", exact=True)).to_be_visible()
        if width == 1440:
            page.goto(f"{origin}/?page=finite-schedule&id={data['editable']}&site={site}")
            moving = page.locator(f"[data-operation='{data['operation']}']")
            occupied = page.locator(f"[data-machine='{data['busy_machine']}'][data-at='2030-07-15T09:07:30']")
            moving.drag_to(occupied)
            expect(page.get_by_role("status").filter(has_text="所选设备已被占用或正在停机")).to_be_visible()
        page.close()
    browser.close()

print("Finite capacity browser: desktop drag conflict, mobile gantt and recorded dispatch yield verified.")
