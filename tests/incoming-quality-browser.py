"""Exercise the receiving and quality roles in two independent browser sessions."""

import json
import os
import sys
from pathlib import Path
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

origin = os.environ["ERP_HTTP_URL"]
assert urlsplit(origin).hostname in {"127.0.0.1", "localhost", "::1"}
fixture = json.loads(Path(sys.argv[1]).read_text(encoding="utf-8-sig"))


def login(browser, email, width):
    page = browser.new_page(viewport={"width": width, "height": 850})
    page.goto(origin)
    page.get_by_label("邮箱").fill(email)
    page.get_by_label("密码").fill("Synthetic fixture only!")
    page.get_by_role("button", name="登录").click()
    page.get_by_role("navigation", name="业务模块").wait_for()
    return page


def form(page, action):
    container = page.locator(f'details:has(> form[action="/?action={action}"])').last
    if container.get_attribute("open") is None:
        container.locator("summary").click()
    return container.locator("form")


def post(panel):
    with panel.page.expect_navigation():
        panel.get_by_role("button", name="提交", exact=True).click()


with sync_playwright() as playwright:
    browser = playwright.chromium.launch(channel=os.getenv("ERP_TEST_CHROME_CHANNEL", "chrome"))
    for width in (1440, 390):
        qa = login(browser, fixture["quality"], width)
        receiver = login(browser, fixture["receiver"], width)
        qa.goto(origin + "/?page=quality")
        plan = form(qa, "publish-inspection-plan")
        plan.locator('select[name="item"]').select_option(str(fixture["item"]))
        plan.locator('select[name="supplier"]').select_option(str(fixture["supplier"]))
        revision = f"WEB-{width}"
        plan.get_by_label("方案版本").fill(revision)
        plan.get_by_label("生效日期").fill("2030-02-04")
        for name, value in [("name", "直径"), ("unit", "mm"), ("low", "9"), ("high", "10")]:
            plan.locator(f'[name="checks[0][{name}]"]').fill(value)
        post(plan)
        expect(qa.get_by_text("已发布来料检验方案 " + revision)).to_be_visible()
        receiver.goto(f"{origin}/?page=purchases&id={fixture['orders'][str(width)]}")
        receipt = form(receiver, "receive-purchase")
        receipt.get_by_label("收货单号").fill(f"RC-{width}")
        receipt.get_by_label("收货日期").fill("2030-02-05")
        receipt.locator('select[name="lines[0][line_id]"]').select_option(index=1)
        receipt.get_by_label("批号", exact=True).fill(f"PIN-{width}")
        receipt.get_by_label("收货库位").select_option(str(fixture["location"]))
        receipt.get_by_label("实收数量").fill("100")
        post(receipt)
        line = receiver.get_by_role("row").filter(has_text=f"PIN-{width}")
        quality_path = line.locator('a[href*="page=quality"]').get_attribute("href")
        qa.goto(origin + quality_path)
        for accepted, isolated, measured in [("0","20","11"), ("80","0","10")]:
            decision = form(qa, "decide-inspection")
            decision.get_by_label("放行数量").fill(accepted)
            decision.get_by_label("隔离数量").fill(isolated)
            decision.get_by_label("直径").fill(measured)
            decision.get_by_label("检验日期").fill("2030-02-05")
            decision.get_by_label("检验依据").fill("逐箱抽检")
            post(decision)
        for method, qty in [("rework","12"), ("scrap","8"), ("reinspect","12")]:
            selector = 'form[action="/?action=dispose-quarantine"]'
            panel = qa.locator(selector).filter(has=qa.locator('input[name="method"]' if method == "reinspect" else 'select[name="method"]'))
            parent = panel.locator("..")
            if parent.get_attribute("open") is None:
                parent.locator("summary").click()
            if method == "reinspect":
                panel.get_by_label("直径").fill("9.5")
            else:
                panel.get_by_label("处置方式").select_option(method)
            panel.get_by_label("处置数量").fill(qty)
            panel.get_by_label("处置日期").fill("2030-02-06")
            panel.get_by_label("审批依据").fill("返工复测及处置记录")
            post(panel)
        expect(qa.get_by_role("region", name="检验与可交库存")).to_contain_text("累计放行 92 ea")
        expect(qa.get_by_role("region", name="处置流水")).to_contain_text("9.5 mm")
        assert qa.evaluate("document.documentElement.scrollWidth === innerWidth")
        qa.close()
        receiver.close()
    browser.close()
print("Incoming quality passed at 1440 and 390 px: publish, receive, measure, isolate, repair, scrap and reinspect.")
