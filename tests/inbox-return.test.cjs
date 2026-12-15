const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');
const assert = require('node:assert/strict');

const root = process.env.CARE_TEST_ROOT || path.resolve(__dirname, '..');
const turn = () => new Promise(resolve => setImmediate(resolve));

function inbox(layout) {
  const html = fs.readFileSync(path.join(root, 'six_client_care/template/clientarea', layout, 'default/index.html'), 'utf8');
  const entry = html.match(/<script defer src="\/plugins\/addon\/([^"]+)"/)[1];
  const script = fs.readFileSync(path.join(root, entry.split('?')[0]), 'utf8');
  const back = html.match(/@click="([^"]+)">返回消息列表</)[1];
  const rows = [{id: 1, read_at: 0}, {id: 2, read_at: 0}];
  let settle, screen;
  async function Axios(request) {
    let data;
    if (request.method === 'put') {
      const token = await new Promise(resolve => { settle = resolve; });
      if (token !== 'saved') throw Object.assign(new Error(token), {code: token});
      rows.find(row => row.id === 1).read_at = 123;
      data = {id: 1};
    } else if (request.url.endsWith('/1')) {
      data = {...rows.find(row => row.id === 1), body: '测试消息'};
    } else {
      const unread = rows.filter(row => !row.read_at);
      const displayed = request.params.unread ? unread : rows;
      const start = (request.params.page - 1) * request.params.limit;
      data = {list: displayed.slice(start, start + request.params.limit).map(row => ({...row})), count: displayed.length, unread: unread.length};
    }
    return {data: {status: 200, data}};
  }
  function Vue(options) {
    Object.assign(this, options.data());
    for (const [name, method] of Object.entries(options.methods)) this[name] = method.bind(this);
    screen = this;
    options.created.call(this);
  }
  const globals = {Vue, Axios, document: {readyState: 'complete', getElementById: () => ({})}, window: {}};
  if (layout === 'pc') Object.assign(globals, {asideMenu: {}, topMenu: {}});
  vm.runInNewContext(script, globals);
  return {screen, rows, settle: value => settle(value), back: () => vm.runInNewContext(back, screen)};
}

for (const layout of ['pc', 'mobile']) {
  for (const outcome of ['saved', '保存失败', 'SIX_SESSION_CHANGED']) {
    test(layout + ' 立即返回并切到未读筛选，保存结果 ' + outcome, async () => {
      const app = inbox(layout);
      const {screen} = app;
      await turn();
      const opening = screen.open(screen.list[0]);
      await turn();
      assert.equal(screen.message.body, '测试消息');
      const returned = app.back();
      screen.onlyUnread = true;
      const filtered = screen.load();
      await turn();
      assert.equal(screen.message, null);
      app.settle(outcome);
      await Promise.all([opening, returned, filtered]);
      const ids = screen.list.map(row => row.id).join(',');
      if (outcome === 'saved') {
        assert.equal(ids, '2');
        assert.equal(screen.unread, 1);
        assert.equal(screen.count, 1);
        assert.equal(screen.error, '');
      } else if (outcome === '保存失败') {
        assert.equal(ids, '1,2');
        assert.equal(screen.unread, 2);
        assert.match(screen.error, /保存失败/);
      } else {
        assert.equal(ids, '');
        assert.equal(screen.unread, 0);
        assert.match(screen.error, /SIX_SESSION_CHANGED/);
      }
      assert.equal(screen.loading, false);
      assert.equal(screen.busy, false);
    });
  }
  test(layout + ' 正常返回以及重读同一封只扣一次', async () => {
    const app = inbox(layout);
    const {screen} = app;
    await turn();
    for (let index = 0; index < 2; index++) {
      const opening = screen.open(screen.list[0]);
      await turn();
      app.settle('saved');
      await opening;
      assert.equal(screen.unread, 1);
      await app.back();
      assert.equal(screen.list[0].read_at, 123);
    }
  });
  test(layout + ' 读完末页唯一未读后返回仍有未读消息的一页', async () => {
    const app = inbox(layout);
    const {screen, rows} = app;
    await turn();
    rows.splice(0, rows.length, ...Array.from({length: 21}, (_, index) => ({id: 21 - index, read_at: 0})));
    screen.onlyUnread = true;
    screen.page = 2;
    await screen.load();
    assert.equal(screen.list[0].id, 1);
    const opening = screen.open(screen.list[0]);
    await turn();
    const returned = app.back();
    app.settle('saved');
    await Promise.all([opening, returned]);
    assert.equal(screen.page, 1);
    assert.equal(screen.unread, 20);
    assert.equal(screen.list.length, 20);
  });
}
