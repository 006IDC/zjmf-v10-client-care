const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');
const assert = require('node:assert/strict');

test('upgrading refreshes the admin records script', () => {
  const version = require('../docs/RELEASE-ASSETS.json').version.slice(1);
  const page = fs.readFileSync(path.join(__dirname, '../six_client_care/template/admin/index.html'), 'utf8');
  assert.ok(page.includes(`/admin/js/index.js?v=${version}"`));
});

function admin() {
  const requests = [];
  let screen;
  function Axios(config) {
    return new Promise((resolve, reject) => {
      requests.push({
        config,
        reply(data) { resolve({data: {status: 200, data}}); },
        fail(message) { reject(new Error(message)); },
      });
    });
  }
  function Vue(options) {
    Object.assign(this, options.data());
    for (const [name, method] of Object.entries(options.methods)) this[name] = method.bind(this);
    screen = this;
  }
  const script = fs.readFileSync(path.join(__dirname, '../six_client_care/template/admin/js/index.js'), 'utf8');
  vm.runInNewContext(script, {
    Vue, Axios, comConfig:{}, comPagination:{},
    document: {readyState: 'complete', getElementById: () => ({})},
    window: {},
    confirm: () => true,
  });
  return {screen, requests};
}

test('switching runs keeps the displayed delivery list on the selected run', async () => {
  const {screen, requests} = admin();
  screen.selectedRun = {id: 11};
  const first = screen.loadDeliveries();
  screen.selectedRun = {id: 22};
  const second = screen.loadDeliveries();
  requests[1].reply({list: [{id: 222, run_id: 22, status: 'failed', attempt: 1}], count: 1});
  await second;
  requests[0].reply({list: [{id: 111, run_id: 11, status: 'failed', attempt: 1}], count: 1});
  await first;
  assert.equal(screen.selectedRun.id, 22);
  assert.equal(screen.deliveries[0].id, 222);
  assert.equal(screen.deliveryCount, 1);
  await screen.retry({id: 111, run_id: 11, status: 'failed', attempt: 1});
  assert.equal(requests.length, 2);
});

test('old delivery request errors cannot erase the current run', async () => {
  const {screen, requests} = admin();
  screen.selectedRun = {id: 11};
  const first = screen.loadDeliveries();
  screen.selectedRun = {id: 22};
  const second = screen.loadDeliveries();
  requests[1].reply({list: [{id: 222, run_id: 22}], count: 1});
  await second;
  requests[0].fail('old request failed');
  await first;
  assert.equal(screen.deliveries[0].id, 222);
  assert.equal(screen.error, '');
});

test('changing run pages cannot display a prior page under the new page number', async () => {
  const {screen, requests} = admin();
  screen.recordRule = {id: 8};
  screen.runPage = 1;
  const first = screen.loadRuns();
  screen.runPage = 2;
  const second = screen.loadRuns();
  requests[1].reply({list: [{id: 22, rule_id: 8}], count: 40});
  await second;
  requests[0].reply({list: [{id: 11, rule_id: 8}], count: 40});
  await first;
  assert.equal(screen.runs[0].id, 22);
  assert.equal(screen.recordsLoading, false);
});

test('failed rule page can be retried and late response cannot replace it', async () => {
  const {screen, requests} = admin();
  screen.ruleCount = 21;
  const first = screen.turnRules(1);
  requests[0].fail('offline');
  await first;
  assert.equal(screen.query.page, 1);
  const retry = screen.turnRules(1);
  requests[1].reply({list: [{id: 2}], count: 21});
  await retry;
  assert.equal(screen.query.page, 2);
  const refresh = screen.loadRules();
  const current = screen.loadRules();
  requests[3].reply({list: [{id: 3}], count: 21});
  await current;
  requests[2].reply({list: [{id: 4}], count: 21});
  await refresh;
  assert.equal(screen.rules[0].id, 3);
});

for (const kind of ['runs', 'deliveries']) {
  test('failed '+kind+' page stays on the displayed page', async () => {
    const {screen, requests} = admin();
    screen.recordRule = {id: 8};
    screen.selectedRun = {id: 17};
    screen[kind === 'runs' ? 'runCount' : 'deliveryCount'] = 21;
    const method = kind === 'runs' ? 'turnRuns' : 'turnDeliveries';
    const field = kind === 'runs' ? 'runPage' : 'deliveryPage';
    const pending = screen[method](1);
    requests[0].fail('offline');
    await pending;
    assert.equal(screen[field], 1);
    const retry = screen[method](1);
    requests[1].reply({list: [{id: 2}], count: 21});
    await retry;
    assert.equal(requests[1].config.params.page, 2);
    assert.equal(screen[field], 2);
  });
}

test('refresh uses the current page without passing a browser event as page number', () => {
  const template = fs.readFileSync(path.join(__dirname, '../six_client_care/template/admin/index.html'), 'utf8');
  for (const name of ['loadRules', 'loadRuns']) assert.ok(template.includes('@click="'+name+'()"'));
});

test('a failed switch never labels the previous deliveries as the new run', async () => {
  const {screen, requests} = admin();
  screen.selectedRun = {id: 1};
  screen.deliveries = [{run_id: 1}];
  screen.deliveryCount = 20;
  const pending = screen.showDeliveries({id: 2});
  requests[0].fail('disconnect');
  await pending;
  assert.equal(screen.selectedRun.id, 2);
  assert.equal(screen.deliveries.length, 0);
  assert.equal(screen.deliveryCount, 0);
  assert.ok(screen.error);
});

test('preview page failure keeps the displayed sample and can be retried', async () => {
  const {screen, requests} = admin();
  screen.previewRule = {id: 7};
  screen.previewData = {total_messages: 21, list: [{client_id: 1}]};
  const pending = screen.loadPreview(null, 2);
  requests[0].fail('disconnect');
  await pending;
  assert.equal(screen.previewData.list[0].client_id, 1);
  assert.equal(screen.previewPage, 1);
  const retry = screen.loadPreview(null, 2);
  requests[1].reply({total_messages: 21, list: [{client_id: 21}]});
  await retry;
  assert.equal(screen.previewPage, 2);
  assert.equal(screen.previewData.list[0].client_id, 21);
});

function editor() {
  const ui = admin();
  ui.screen.$refs = {};
  ui.screen.$nextTick = fn => fn();
  ui.screen.searchClients = () => {};
  return ui;
}

test('a slow edit cannot overwrite the newer rule or a new draft', async () => {
  const {screen, requests} = editor();
  const first = screen.edit(1);
  const second = screen.edit(2);
  requests[1].reply({id: 2, title: 'second', channel: 'inbox'});
  await second;
  screen.form.title = 'unsaved';
  requests[0].reply({id: 1, title: 'first', channel: 'email'});
  await first;
  assert.equal(screen.form.id, 2);
  assert.equal(screen.form.title, 'unsaved');

  screen.view = 'rules';
  const pending = screen.edit(3);
  screen.newRule();
  requests[2].reply({id: 3, title: 'third'});
  await pending;
  assert.equal(screen.form.id, undefined);
});

test('sample output belongs only to the rule being edited', async () => {
  const {screen, requests} = editor();
  screen.newRule();
  const sample = screen.syntheticTest();
  const leaving=screen.backToRules();
  screen.answer(true);
  await leaving;
  screen.newRule();
  requests[0].reply({title: 'old sample'});
  await sample;
  assert.equal(screen.syntheticResult, null);
  screen.syntheticResult = {title: 'old sample'};
  screen.newRule();
  assert.equal(screen.syntheticResult, null);
});

test('a pending save cannot leave the editor and replace another draft', async () => {
  const {screen, requests} = editor();
  screen.newRule();
  const saving = screen.save(true);
  screen.backToRules();
  assert.equal(screen.view, 'editor');
  requests[0].fail('preview failed');
  await saving;
  assert.equal(screen.busy, false);
  const leaving=screen.backToRules();
  screen.answer(true);
  await leaving;
  assert.equal(screen.view, 'rules');
});

test('产品状态仅在实际匹配产品时进入投递范围，明确模拟与实际模式',()=>{
  const {screen:v}=admin();
  const r={channel:'inbox',granularity:'client',filters:{client_ids:[],group_ids:[],product_ids:[],module_names:[],host_statuses:['Active']}};
  assert.match(v.deliverySummary(r),/模拟投递.*全部正常客户/);
  v.meta.live_delivery=true;
  r.granularity='host';
  assert.match(v.deliverySummary(r),/实际投递.*使用中.*每个匹配产品/);
  r.granularity='client';r.filters.product_ids=[54];
  assert.match(v.audienceSummary(r),/1 个商品.*持有匹配产品.*每位客户/);
});
