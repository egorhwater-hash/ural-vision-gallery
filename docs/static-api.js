/* Статическая демонстрационная версия для GitHub Pages.
   Подменяет fetch к api/: публичные данные берёт из static-data.js,
   изменение данных недоступно и честно сообщает об этом. */
(function () {
  'use strict';

  var data = window.__STATIC_DATA__ || {};
  var origFetch = window.fetch.bind(window);

  function today() {
    var d = new Date();
    var m = String(d.getMonth() + 1).padStart(2, '0');
    var day = String(d.getDate()).padStart(2, '0');
    return d.getFullYear() + '-' + m + '-' + day;
  }

  /* статус проекта вычисляется по датам текущего дня, как в PHP */
  function recalc(item) {
    if (!item) return item;
    var t = today();
    var state = 'current';
    if (item.date_start && t < item.date_start) state = 'soon';
    else if (item.date_end && t > item.date_end) state = 'archive';
    item.state = state;
    return item;
  }

  function json(obj, status) {
    return new Response(JSON.stringify(obj), {
      status: status || 200,
      headers: {'Content-Type': 'application/json; charset=utf-8'}
    });
  }

  var DEMO_ERROR = 'Это демонстрационная копия сайта на GitHub Pages. '
    + 'Вход, отзывы, подписка и редактирование доступны в полной PHP-версии.';

  window.fetch = function (input, init) {
    var url = typeof input === 'string' ? input : (input && input.url) || '';
    if (url.indexOf('api/') !== 0) return origFetch(input, init);

    var method = ((init && init.method) || 'GET').toUpperCase();
    if (method !== 'GET') return Promise.resolve(json({ok: false, error: DEMO_ERROR}, 403));

    var q = url.slice(4);
    var parts = q.split('?');
    var file = parts[0];
    var params = new URLSearchParams(parts[1] || '');
    var action = params.get('action');

    if (file === 'auth.php' && action === 'me') return Promise.resolve(json(data.me));

    if (file === 'tickets.php' && action === 'prices') return Promise.resolve(json(data.prices));

    if (file === 'exhibitions.php' && action === 'list') {
      var items = (data.list.items || []).map(function (x) {
        return recalc(Object.assign({}, x));
      });
      var query = (params.get('q') || '').trim().toLowerCase();
      if (query) {
        items = items.filter(function (x) {
          var full = (data.exhibitions && data.exhibitions[x.slug]
            && data.exhibitions[x.slug].item) || {};
          var hay = [x.title, x.short_description, (x.artists || []).join(' '), full.longread || '']
            .join(' ').toLowerCase();
          return hay.indexOf(query) !== -1;
        });
      }
      return Promise.resolve(json({ok: true, items: items}));
    }

    if (file === 'exhibitions.php' && action === 'get') {
      var slug = params.get('slug');
      var ex = data.exhibitions && data.exhibitions[slug];
      if (!ex) return Promise.resolve(json({ok: false, error: 'Проект не найден'}, 404));
      var copy = JSON.parse(JSON.stringify(ex));
      recalc(copy.item);
      return Promise.resolve(json(copy));
    }

    if (file === 'reviews.php' && action === 'list') {
      var s = params.get('slug');
      var rev = (data.reviews && data.reviews[s]) || {ok: true, items: [], count: 0, average: null};
      return Promise.resolve(json(rev));
    }

    return Promise.resolve(json({ok: false, error: DEMO_ERROR}, 404));
  };
})();
