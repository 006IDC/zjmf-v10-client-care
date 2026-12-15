(function () {
  'use strict';
  // Compatibility for cached theme/mobile HTML. The business behavior belongs to the plugin.
  var script = document.createElement('script');
  script.src = '/plugins/addon/six_client_care/template/clientarea/pc/default/js/index.js?v=0.4.1';
  script.onerror = function () {
    var root = document.getElementById('six-care-inbox');
    if (root) { root.removeAttribute('v-cloak'); root.textContent = '消息页面暂不可用，请返回服务页面。'; }
  };
  document.head.appendChild(script);
})();
