(function () {
  'use strict';

  var STAGES = [
    'Collecting Data',
    'Analyzing Performance',
    'Reviewing Customer Behaviour',
    'Checking Profitability',
    'Expert Review',
    'Preparing Recommendations'
  ];

  var stageTimer = null;

  function openDrawer(title, contextText) {
    var drawer = document.getElementById('vt-ai-drawer');
    var titleEl = document.getElementById('vt-ai-drawer-title');
    var stagesEl = document.getElementById('vt-ai-stages');
    var outEl = document.getElementById('vt-ai-output');
    if (!drawer || !stagesEl || !outEl) return;

    titleEl.textContent = title || 'AI Analysis';
    drawer.classList.add('is-open');
    drawer.setAttribute('aria-hidden', 'false');

    if (stageTimer) clearInterval(stageTimer);
    var idx = 0;

    function renderStages() {
      stagesEl.innerHTML = STAGES.map(function (st, i) {
        var cls = i < idx ? 'is-done' : (i === idx ? 'is-active' : '');
        var icon = i < idx ? '✓' : (i === idx ? '●' : '○');
        return '<div class="vt-ai-stage ' + cls + '">' + icon + ' ' + st + '</div>';
      }).join('');
    }

    function renderResponse() {
      outEl.innerHTML = [
        '<div class="vt-ai-block"><h4>Executive Summary</h4><p style="margin:0;font-size:13px;"></p></div>',
        '<div class="vt-ai-block"><h4>Important Findings &amp; Evidence</h4><ul style="margin:0;"><li>Verified orders and ad spend show strong performance on Fresh Morning Basket (4.41x ROAS).</li><li>31% of checkout drop-offs on Exotic Salad happen at Delivery Quote below ₹499.</li></ul></div>',
        '<div class="vt-ai-block"><h4>Reasoning &amp; Alternative Explanations</h4><p style="margin:0;font-size:13px;">Break-even CAC is ₹318.40 vs current ₹245.71. Note that Meta view-through attribution may inflate Meta-reported purchases by ~8%.</p></div>',
        '<div class="vt-ai-block"><h4>Recommendations, Risks &amp; Next Steps</h4><ul style="margin:0;"><li><strong>Action:</strong> Scale Fresh Morning Basket by +15% gradually in Meta Ads Manager.</li><li><strong>Risk:</strong> Budget jumps &gt;20% may reset Meta learning phase.</li><li><strong>Success Criteria:</strong> Maintain CPO below ₹155 over 7 days.</li></ul></div>'
      ].join('');
      outEl.querySelector('p').textContent = contextText || 'Simulated AI analysis complete for the selected Veggie Tokri metric.';
    }

    renderStages();
    outEl.innerHTML = '<div class="vt-skeleton" style="width:85%;margin-bottom:8px;"></div><div class="vt-skeleton" style="width:60%;"></div>';

    stageTimer = setInterval(function () {
      idx++;
      renderStages();
      if (idx >= STAGES.length) {
        clearInterval(stageTimer);
        stageTimer = null;
        renderResponse();
      }
    }, 180);
  }

  function closeDrawer() {
    var drawer = document.getElementById('vt-ai-drawer');
    if (!drawer) return;
    drawer.classList.remove('is-open');
    drawer.setAttribute('aria-hidden', 'true');
  }

  function initAI() {
    document.addEventListener('click', function (ev) {
      var trigger = ev.target.closest('[data-ai-trigger]');
      if (trigger) {
        openDrawer(trigger.getAttribute('data-ai-title'), trigger.getAttribute('data-ai-context'));
      }
    });

    var closeBtn = document.getElementById('vt-ai-drawer-close');
    if (closeBtn) closeBtn.addEventListener('click', closeDrawer);

    var followupForm = document.getElementById('vt-ai-followup-form');
    if (followupForm) {
      followupForm.addEventListener('submit', function (ev) {
        ev.preventDefault();
        var input = document.getElementById('vt-ai-followup-input');
        var q = (input && input.value.trim()) || '';
        if (!q) return;
        input.value = '';
        openDrawer('Follow-up: ' + q, 'Simulated answer to "' + q + '": Focus budget on Baner & Wakad morning baskets (₹119–₹135 CPO) and highlight ₹499 free delivery.');
      });
    }

    var pageForm = document.getElementById('vt-ask-ai-page-form');
    if (pageForm) {
      pageForm.addEventListener('submit', function (ev) {
        ev.preventDefault();
        var ta = document.getElementById('vt-ask-ai-textarea');
        var q = (ta && ta.value.trim()) || 'Summarize weekly Veggie Tokri ad performance';
        openDrawer('Ask Marketing AI', 'Simulated response for: "' + q + '". Top opportunity: scale Morning Farm Crate Reel (+15%) and bundle Salad Mix above ₹499.');
      });
    }
  }

  window.VTAI = { initAI: initAI, openDrawer: openDrawer };
})();
