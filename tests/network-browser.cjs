'use strict';

const assert = require('node:assert/strict');
const { writeFileSync } = require('node:fs');
const { join } = require('node:path');
const { chromium } = require(process.env.ERP_TEST_PLAYWRIGHT || 'playwright');
const env = process.env;

async function signIn(page) {
  await page.goto(env.ERP_HTTP_URL);
  await page.getByLabel('邮箱').fill(env.ERP_NETWORK_BROWSER_EMAIL);
  await page.getByLabel('密码').fill(env.ERP_NETWORK_BROWSER_PASSWORD);
  await page.getByRole('button', {name: '登录', exact: true}).press('Enter');
  await page.getByRole('navigation', {name: '业务模块'}).waitFor();
}

async function checkPlantSignoff(page) {
  const line = env.ERP_NETWORK_BROWSER_CAP_LINE;
  const evidence = env.ERP_TEST_NETWORK_EVIDENCE;
  const receipts = [];
  for (const [plant, peer, site, width] of [['MOLD', 'PACK', env.ERP_NETWORK_BROWSER_MOLD, 1440],
    ['PACK', 'MOLD', env.ERP_NETWORK_BROWSER_PACK, 390]]) {
    await page.setViewportSize({width, height: 900});
    await page.goto(env.ERP_HTTP_URL + env.ERP_NETWORK_BROWSER_SCENARIO);
    const release = page.locator('details.operation').filter({has: page.getByText('发布已签认建议', {exact: true})});
    await release.locator('summary').press('Enter');
    await release.getByText('尚未选择建议行。', {exact: true}).waitFor();
    await release.getByLabel('选择建议行').selectOption(line);
    const selected = release.getByRole('list', {name: '本次选中的建议行'});
    await selected.getByText(`#${line} · 跨厂调拨 · MOLD → PACK`, {exact: true}).waitFor();
    if (evidence) await release.screenshot({path: join(evidence, `selected-plan-line-${width}.png`)});

    await page.goto(env.ERP_HTTP_URL + '/?page=plant-inbox');
    await page.getByLabel('工厂', {exact: true}).first().selectOption(site);
    await page.getByRole('button', {name: '切换工厂', exact: true}).press('Enter');
    const group = page.getByRole('region', {name: `责任厂 ${plant}`, exact: true});
    await group.waitFor();
    assert.equal(await page.getByRole('region', {name: `责任厂 ${peer}`, exact: true}).count(), 0);
    const signoff = group.locator('details.operation').filter({has: page.getByText(`签认 ${plant} 的建议 ${line}`, {exact: true})});
    await signoff.locator('summary').press('Enter');
    assert.equal(await signoff.locator('[name="line"]').inputValue(), line);
    assert.equal(await signoff.locator('[name="site"]').inputValue(), site);
    await signoff.getByLabel('责任中心').selectOption(env.ERP_NETWORK_BROWSER_DEPARTMENT);
    await signoff.getByLabel('决定').selectOption('1');
    await signoff.getByLabel('承诺日期').fill('2027-01-08');
    await signoff.getByLabel('依据或否决原因').fill(`Signed at ${plant}`);
    if (evidence) await signoff.screenshot({path: join(evidence, `plant-signoff-${width}.png`)});
    await signoff.getByRole('button', {name: '提交', exact: true}).press('Enter');
    const row = page.getByRole('row').filter({has: page.getByRole('cell', {name: `Signed at ${plant}`, exact: true})});
    await row.getByRole('cell', {name: '2027-01-08', exact: true}).waitFor();
    const cells = await row.getByRole('cell').allTextContents();
    const receipt = Number(cells[6]);
    assert.ok(receipt > 0);
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    receipts.push({width, site, plant, approval_id: receipt, selected_line_ids: [Number(line)], promised_on: '2027-01-08'});
  }
  assert.notEqual(receipts[0].approval_id, receipts[1].approval_id);
  if (evidence) writeFileSync(join(evidence, 'plant-signoff.json'), JSON.stringify(receipts, null, 2) + '\n');
  console.log(JSON.stringify(receipts));
}

async function checkSourcingCosts(page) {
  const cases = JSON.parse(env.ERP_NETWORK_BROWSER_COST_CASES);
  for (const width of [1440, 390]) {
    await page.setViewportSize({width, height: 900});
    for (const fixture of cases) {
      assert.equal((await page.goto(env.ERP_HTTP_URL + fixture.url)).status(), 200);
      const comparison = page.locator('#plan-compare');
      await comparison.getByText(new RegExp(fixture.code)).waitFor();
      const option = comparison.getByRole('heading', {name: fixture.method, exact: true}).locator('..');
      for (const [label, expected] of [['参考单价', fixture.unit], ['较选中建议单价差', fixture.difference], ['预计可用日', '2027-01-07']]) {
        const field = option.locator('dt').filter({hasText: new RegExp('^' + label + '$')});
        assert.equal(await field.locator('xpath=following-sibling::dd').textContent(), expected);
      }
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
      if (env.ERP_TEST_NETWORK_EVIDENCE) {
        await comparison.screenshot({path: join(env.ERP_TEST_NETWORK_EVIDENCE, `sourcing-${fixture.code}-${width}.png`)});
      }
    }
  }
  return cases.map(({code, method, unit, difference}) => ({code, method, unit, difference}));
}

async function run() {
  const browser = await chromium.launch({executablePath: env.ERP_TEST_CHROME, headless: true});
  try {
    const page = await browser.newPage({viewport: {width: 1440, height: 900}});
    const failures = [];
    page.on('pageerror', error => failures.push(error.message));
    await signIn(page);
    if (process.argv[2] === 'signoff') {
      await checkPlantSignoff(page);
      assert.deepEqual(failures, []);
      return;
    }
    const sourcingCosts = await checkSourcingCosts(page);
    await page.setViewportSize({width: 1440, height: 900});
    await page.goto(env.ERP_HTTP_URL + env.ERP_NETWORK_BROWSER_SCENARIO);
    await page.getByRole('heading', {name: '交期与成本比较', exact: true}).waitFor();
    await page.getByRole('heading', {name: '按工厂与周查看缺口', exact: true}).waitFor();
    const shortage = page.getByText('缺料 −80 ea', {exact: true});
    const plantWeek = page.locator('details.plant-week').filter({has: shortage});
    await plantWeek.locator('summary').press('Enter');
    await shortage.waitFor();
    await plantWeek.getByRole('link', {name: '比较 NET-CAP 的路径', exact: true}).press('Enter');
    const comparison = page.locator('#plan-compare');
    assert.deepEqual(await comparison.getByRole('heading', {level: 3}).allTextContents(), ['跨厂调拨', '自产', '委外']);
    for (const label of ['跨厂调拨', '自产', '委外']) {
      await comparison.getByRole('heading', {name: label, exact: true}).waitFor();
    }
    await comparison.getByText('冻结供需校验值', {exact: true}).press('Enter');
    await comparison.getByText(env.ERP_NETWORK_BROWSER_FROZEN_DIGEST, {exact: true}).waitFor();
    const transferChoice = comparison.getByRole('heading', {name: '跨厂调拨', exact: true}).locator('..');
    const transferValues = (await transferChoice.locator('dd').allTextContents()).map(value => value.trim().replace(/\s+/g, ' '));
    assert.ok(transferValues.includes('80 ea'), await transferChoice.innerText());
    assert.ok(transferValues.includes('2.50 CNY'), await transferChoice.innerText());
    assert.equal(await comparison.getByText('未启用此供应策略', {exact: true}).count(), 2);
    assert.equal(await page.locator('[name="preview_line"]').inputValue(), env.ERP_NETWORK_BROWSER_CAP_LINE);
    if (env.ERP_TEST_NETWORK_EVIDENCE) await comparison.screenshot({path: join(env.ERP_TEST_NETWORK_EVIDENCE, 'three-paths-desktop.png')});
    await page.setViewportSize({width: 390, height: 850});
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    assert.equal(await comparison.locator('.plan-compare-methods').evaluate(node => getComputedStyle(node).gridTemplateColumns.split(' ').length), 1);
    if (env.ERP_TEST_NETWORK_EVIDENCE) await comparison.screenshot({path: join(env.ERP_TEST_NETWORK_EVIDENCE, 'three-paths-mobile.png')});
    await page.setViewportSize({width: 1440, height: 900});
    const range = page.getByRole('slider', {name: '相对需求日调整天数'});
    for (let i = 0; i < 5; i++) await range.press('ArrowLeft');
    await page.getByRole('button', {name: '查询', exact: true}).press('Enter');
    const details = page.locator('dl.record');
    await details.getByText('2027-01-05', {exact: true}).waitFor();
    assert.equal(await details.locator('div').filter({has: page.getByText('试排交期缺量', {exact: true})}).locator('dd').textContent(), '80');
    const scenario = page.url();
    if (env.ERP_TEST_NETWORK_EVIDENCE) await details.screenshot({path: join(env.ERP_TEST_NETWORK_EVIDENCE, 'plan-preview-desktop.png')});
    if (env.ERP_TEST_NETWORK_EVIDENCE && env.ERP_TEST_VISUAL_MODULE) {
      const {captureVisualStates} = require(env.ERP_TEST_VISUAL_MODULE);
      await captureVisualStates(chromium, {
        project: 'manufacturing-erp', executablePath: env.ERP_TEST_CHROME,
        output: join(env.ERP_TEST_NETWORK_EVIDENCE, 'visual'), target: scenario,
        content: '#plan-compare', control: '#plan-compare summary', storageState: await page.context().storageState(),
        exercise: async current => {
          await current.keyboard.press('Enter');
          const digest = current.locator('#plan-compare code');
          await digest.waitFor();
          assert.equal((await digest.textContent()).trim(), env.ERP_NETWORK_BROWSER_FROZEN_DIGEST);
        },
      });
    }
    if (env.ERP_TEST_NETWORK_EVIDENCE && env.ERP_TEST_COLD_MODULE) {
      const {measureColdLoads} = require(env.ERP_TEST_COLD_MODULE);
      const target = new URL(scenario);
      target.hash = '';
      await measureColdLoads(browser, {
        project: 'manufacturing-erp', target: target.href, selector: 'dl.record',
        output: join(env.ERP_TEST_NETWORK_EVIDENCE, 'cold-load.json'), storageState: await page.context().storageState(),
      });
    }

    const transit = env.ERP_HTTP_URL + env.ERP_NETWORK_BROWSER_TRANSIT;
    await page.goto(transit);
    await details.getByText('部分到货', {exact: true}).waitFor();
    const numbers = [];
    for (const label of ['已发','已收','在途']) {
      numbers.push(await details.locator('div').filter({has: page.getByText(label, {exact: true})}).locator('dd').textContent());
    }
    assert.deepEqual(numbers, ['80','78','2']);
    await page.getByRole('row').filter({hasText: 'IN-ONE'}).getByText('NET-CAPS', {exact: true}).waitFor();
    for (const width of [768, 390, 320]) {
      await page.setViewportSize({width, height: 850});
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `overflow at ${width}`);
    }
    if (env.ERP_TEST_NETWORK_EVIDENCE) await details.screenshot({path: join(env.ERP_TEST_NETWORK_EVIDENCE, 'partial-transfer-mobile.png')});
    await page.getByRole('link', {name: '来源情景 v1', exact: true}).press('Enter');
    await page.getByRole('heading', {name: /^集团计划情景 /}).waitFor();
    assert.equal(new URL(page.url()).searchParams.get('id'), new URL(scenario).searchParams.get('id'));
    assert.equal(new URL(page.url()).searchParams.get('preview_line'), env.ERP_NETWORK_BROWSER_CAP_LINE);

    const currentLedger = await page.getByLabel('账套').inputValue();
    for (const width of [1440, 390]) {
      await page.setViewportSize({width, height: 900});
      await page.goto(env.ERP_HTTP_URL + '/?page=plant-inbox');
      await page.getByLabel('工厂', {exact: true}).first().selectOption(env.ERP_NETWORK_BROWSER_PACK);
      await page.getByRole('button', {name: '切换工厂', exact: true}).press('Enter');
      const packingRow = page.getByRole('row').filter({has: page.getByRole('cell', {name: 'PACK', exact: true})})
        .filter({has: page.getByRole('cell', {name: env.ERP_NETWORK_BROWSER_CAP_LINE, exact: true})});
      await packingRow.waitFor();
      await page.goto(transit);
      await details.getByText('部分到货', {exact: true}).waitFor();
      await page.getByText('登记分批验收', {exact: true}).press('Enter');
      await page.getByLabel('本厂收货单号').fill('LOCAL-UNSAVED');
      await page.getByLabel('工厂', {exact: true}).first().selectOption(env.ERP_NETWORK_BROWSER_FINISH);
      await page.getByRole('button', {name: '切换工厂', exact: true}).press('Enter');
      await page.getByRole('heading', {name: '跨厂在途台账', exact: true}).waitFor();
      assert.equal(await page.getByLabel('账套').inputValue(), currentLedger);
      assert.equal(await page.getByLabel('本厂收货单号').count(), 0);
      assert.equal(await page.getByText('NET-CAP', {exact: true}).count(), 0);
      assert.equal((await page.goto(transit)).status(), 404);
      await page.goto(env.ERP_HTTP_URL + '/?page=plant-inbox');
      assert.equal(await page.getByRole('row').filter({hasText: /PACK/}).count(), 0);
      assert.equal(await page.getByLabel('工厂', {exact: true}).first().inputValue(), env.ERP_NETWORK_BROWSER_FINISH);
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
      if (env.ERP_TEST_NETWORK_EVIDENCE) await page.screenshot({path: join(env.ERP_TEST_NETWORK_EVIDENCE, 'factory-switch-' + width + '.png')});
    }

    await page.getByLabel('账套').selectOption(env.ERP_NETWORK_BROWSER_OTHER_ORG);
    await page.getByRole('button', {name: '切换', exact: true}).press('Enter');
    await page.getByRole('heading', {name: '待办事项', exact: true}).waitFor();
    assert.equal(await page.locator('[name="selected_line_ids[]"]').count(), 0);
    assert.equal((await page.goto(scenario)).status(), 404);
    assert.equal((await page.goto(transit)).status(), 404);
    assert.equal(await page.getByText('NET-CAPS', {exact: true}).count(), 0);
    assert.deepEqual(failures, []);
    const result = {chromium: browser.version(), dispatched: 80, received: 78, outstanding: 2, sourcingCosts,
      batch: 'NET-CAPS', widths: [1440, 768, 390, 320], checks: ['same-ledger-factory-switch', 'organization-switch', 'former-links-404',
        'plan-date-preview', 'transfer-plan-origin', 'frozen-demand-three-paths']};
    console.log(JSON.stringify(result));
  } finally {
    await browser.close();
  }
}

run().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
