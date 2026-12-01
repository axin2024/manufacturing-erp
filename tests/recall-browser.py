"""A previously opened dispatch form competes with quality containment; sales resumes the pending notices."""

import json
import os
import sys
from pathlib import Path
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

origin = os.environ["ERP_HTTP_URL"]
assert urlsplit(origin).hostname in {"localhost", "127.0.0.1", "::1"}


def sign_in(browser, email, width):
    page = browser.new_page(viewport={"width": width, "height": 850})
    page.goto(origin)
    page.get_by_label("邮箱").fill(email)
    page.get_by_label("密码").fill("Synthetic fixture only!")
    page.get_by_role("button", name="登录").click()
    page.get_by_role("navigation", name="业务模块").wait_for()
    return page


def operation(page, action):
    panel = page.locator(f'details:has(> form[action="/?action={action}"])')
    if panel.get_attribute("open") is None:
        panel.locator("summary").click()
    return panel.locator("form")


with sync_playwright() as playwright:
    browser = playwright.chromium.launch(channel=os.getenv("ERP_TEST_CHROME_CHANNEL", "chrome"))
    for width, path in zip([1440, 390], sys.argv[1:], strict=True):
        data = json.loads(Path(path).read_text(encoding="utf-8-sig"))
        warehouse = sign_in(browser, data["warehouse"], width)
        warehouse.goto(f"{origin}/?page=shipments&customer={data['customer']}")
        shipping = operation(warehouse, "dispatch-delivery")
        shipping.get_by_label("交货单号").fill("LATE")
        shipping.get_by_label("交货日期").fill(data["day"])
        shipping.locator("select").select_option(str(data["reservation"]))
        shipping.get_by_label("实发数量").fill("12")
        qa = sign_in(browser, data["quality"], width)
        qa.goto(f"{origin}/?page=quality&id={data['quality_case']}")
        expect(qa.get_by_role("region", name="抽检实测记录")).to_contain_text("超限")
        qa.goto(origin + "/?page=recalls")
        recall = operation(qa, "open-recall")
        recall.get_by_label("原批库存记录号").fill(str(data["lot"]))
        recall.get_by_label("召回日期").fill(data["day"])
        recall.get_by_label("缺陷原因").fill("来料复核超限")
        recall.get_by_role("button", name="提交").click()
        table = qa.get_by_role("region", name="冻结与通知回执")
        expect(table).to_contain_text("在库冻结")
        expect(table).to_contain_text("签收客户通知")
        expect(table).to_contain_text("在途通知")
        case_url = qa.url
        with warehouse.expect_response(lambda r: "action=dispatch-delivery" in r.url) as result:
            shipping.get_by_role("button", name="提交").click()
        assert result.value.status == 409, result.value.status
        expect(warehouse.get_by_text("冻结。", exact=False).first).to_be_visible()
        qa.close()
        warehouse.close()
        sales = sign_in(browser, data["sales"], width)
        for remaining in (2, 1):
            sales.goto(case_url)
            proof = operation(sales, "ack-recall")
            options = proof.locator("select option:not([value=''])")
            expect(options).to_have_count(remaining)
            proof.locator("select").select_option(index=1)
            proof.get_by_label("通知回执编号").fill(f"CS-{remaining}")
            proof.get_by_role("button", name="提交").click()
            expect(sales.get_by_role("region", name="冻结与通知回执")).to_contain_text(f"CS-{remaining}")
        expect(sales.locator('form[action="/?action=ack-recall"]')).to_have_count(0)
        expect(sales.get_by_role("region", name="受影响工单")).to_contain_text("W2")
        assert sales.evaluate("document.documentElement.scrollWidth === innerWidth")
        sales.close()
    browser.close()
print("Recall handoff passed at 1440 and 390 px: stale dispatch blocked, frozen stock retained, two missing notices acknowledged.")
