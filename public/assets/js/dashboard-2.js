(() => {
  'use strict';

  const unavailable = 'Indisponível';
  const setText = (id, value) => {
    const node = document.getElementById(id);
    if (node) node.textContent = value === null || value === undefined ? unavailable : String(value);
  };
  const safeCount = value => Number.isSafeInteger(value) && value >= 0 ? value : null;
  const format = value => new Intl.NumberFormat('pt-BR').format(value);
  let expandedCard = null;
  let previousFocus = null;
  let lastUnitPayload = null;
  let selectedPeriod = 30;

  function setLoading(isLoading) {
    const shell = document.getElementById('dashboard2');
    if (!shell) return;
    shell.classList?.toggle('dashboard2-loading', isLoading);
    shell.setAttribute?.('aria-busy', String(isLoading));
    if (typeof shell.querySelectorAll !== 'function') return;
    shell.querySelectorAll('.dashboard2-card, .dashboard2-unit-kpi').forEach(card => {
      card.setAttribute('aria-busy', String(isLoading));
      let skeleton = card.querySelector(':scope > .dashboard2-skeleton');
      if (isLoading && !skeleton) {
        skeleton = document.createElement('span');
        skeleton.className = 'dashboard2-skeleton';
        skeleton.setAttribute('aria-hidden', 'true');
        for (let index = 0; index < 4; index += 1) {
          const line = document.createElement('i');
          line.className = `dashboard2-skeleton-line dashboard2-skeleton-line--${index + 1}`;
          skeleton.append(line);
        }
        card.append(skeleton);
      } else if (!isLoading) skeleton?.remove();
    });
  }

  function closeExpandedCard() {
    if (!expandedCard) return;
    const card = expandedCard;
    card.classList.remove('is-expanded');
    card.removeAttribute('role');
    card.removeAttribute('aria-modal');
    card.removeAttribute('tabindex');
    document.querySelectorAll('[data-dashboard2-inert="true"]').forEach(node => {
      node.inert = false;
      delete node.dataset.dashboard2Inert;
    });
    document.body.classList.remove('dashboard2-has-expanded-card');
    const button = card.querySelector('.dashboard2-expand-toggle');
    if (button) {
      button.setAttribute('aria-expanded', 'false');
      button.setAttribute('aria-label', `Expandir ${button.dataset.title}`);
      button.innerHTML = '<svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="5" cy="12" r="1.5"></circle><circle cx="12" cy="12" r="1.5"></circle><circle cx="19" cy="12" r="1.5"></circle></svg>';
    }
    expandedCard = null;
    if (previousFocus?.isConnected) previousFocus.focus();
    previousFocus = null;
  }

  function initExpandableCards() {
    const shell = document.getElementById('dashboard2');
    if (!shell || typeof shell.querySelectorAll !== 'function') return;
    shell.querySelectorAll('.dashboard2-card, .dashboard2-unit-kpi').forEach(card => {
      const heading = card.querySelector('h2, h3');
      const header = card.querySelector(':scope > header');
      if (!heading || !header) return;
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'dashboard2-expand-toggle';
      button.dataset.title = heading.textContent.trim();
      button.setAttribute('aria-expanded', 'false');
      button.setAttribute('aria-label', `Expandir ${button.dataset.title}`);
      button.innerHTML = '<svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="5" cy="12" r="1.5"></circle><circle cx="12" cy="12" r="1.5"></circle><circle cx="19" cy="12" r="1.5"></circle></svg>';
      button.addEventListener('click', () => {
        if (expandedCard === card) { closeExpandedCard(); return; }
        if (expandedCard) closeExpandedCard();
        previousFocus = button;
        expandedCard = card;
        card.classList.add('is-expanded');
        card.setAttribute('role', 'dialog');
        card.setAttribute('aria-modal', 'true');
        card.setAttribute('aria-labelledby', heading.id);
        card.tabIndex = -1;
        button.setAttribute('aria-expanded', 'true');
        button.setAttribute('aria-label', `Fechar ${button.dataset.title}`);
        button.innerHTML = '<svg aria-hidden="true" viewBox="0 0 24 24"><path d="m6 6 12 12M18 6 6 18"></path></svg>';
        document.body.classList.add('dashboard2-has-expanded-card');
        let branch = card;
        while (branch.parentElement) {
          const parent = branch.parentElement;
          [...parent.children].forEach(node => {
            if (node !== branch) { node.inert = true; node.dataset.dashboard2Inert = 'true'; }
          });
          branch = parent;
          if (branch === document.body) break;
        }
        card.focus();
      });
      header.append(button);
    });
    document.addEventListener('keydown', event => {
      if (!expandedCard) return;
      if (event.key === 'Escape') { event.preventDefault(); closeExpandedCard(); return; }
      if (event.key !== 'Tab') return;
      const focusable = [...expandedCard.querySelectorAll('button:not(:disabled), a[href], canvas[tabindex], [tabindex="0"]')];
      if (!focusable.length) { event.preventDefault(); expandedCard.focus(); return; }
      const first = focusable[0];
      const last = focusable[focusable.length - 1];
      if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
      else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    });
  }
  const unitDemoMetrics = {
    offices: { value: '148', delta: '↑ +18%', negative: false, chart: { type: 'bar', labels: ['1', '6', '11', '16', '21', '26'], datasets: [{ label: 'Ofícios expedidos', data: [12, 17, 21, 25, 31, 42], color: '#7b20e8' }], options: { hideAxes: true } } },
    letters: { value: '86 / 73', delta: '↑ +12%', negative: false, chart: { type: 'barline', labels: ['1', '6', '11', '16', '21', '26'], datasets: [{ type: 'bar', label: 'Expedidas', data: [10, 15, 12, 21, 20, 28], color: '#7b20e8' }, { type: 'bar', label: 'Recebidas', data: [7, 11, 10, 15, 18, 22], color: '#38bd63' }], options: { hideAxes: true, groupedBars: true, barPercentage: .7, categoryPercentage: .72 } } },
    edicts: { value: '12', delta: '↓ −5%', negative: true, chart: { type: 'line', labels: ['1', '6', '11', '16', '21', '26', '30'], datasets: [{ label: 'Editais expedidos', data: [1, 3, 2, 5, 3, 6, 4], color: '#7b20e8', tension: 0, pointRadius: 0 }], options: { hideAxes: true } } },
    protection: { value: '7', delta: '↑ +8%', negative: false, chart: { type: 'bar', labels: ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun'], datasets: [{ label: 'Medidas protetivas cadastradas', data: [1, 1, 2, 1, 1, 1], color: '#6726e5' }], options: { hideAxes: true } } },
    guides: { value: '52', delta: '↑ +14%', negative: false, chart: { type: 'area', labels: ['1', '6', '11', '16', '21', '26'], datasets: [{ label: 'Guias expedidas', data: [6, 11, 9, 15, 14, 21], color: '#7b20e8', fill: true, pointRadius: 0 }], options: { hideAxes: true } } },
    hearings: { value: '39', delta: '↓ −8%', negative: true, chart: { type: 'line', labels: ['1', '6', '11', '16', '21', '26'], datasets: [{ label: 'Audiências cadastradas', data: [7, 9, 8, 12, 10, 15], color: '#7b20e8', stepped: true, pointRadius: 0 }], options: { hideAxes: true } } },
  };

  const iconMarkup = Object.freeze({
    mail: '<svg aria-hidden="true" viewBox="0 0 24 24"><rect x="3.5" y="5.5" width="17" height="13" rx="2"></rect><path d="m4.5 7 7.5 5.5L19.5 7"></path></svg>',
    guide: '<svg aria-hidden="true" viewBox="0 0 24 24"><path d="M5 3.5h10l4 4V20H5z"></path><path d="M15 3.5v4h4M8 12h8M8 15.5h6"></path></svg>',
    announcement: '<svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3.5 10v4h3l8 4V6l-8 4h-3ZM14.5 8l3-2M14.5 16l3 2"></path><path d="M17.5 9.5a4 4 0 0 1 0 5"></path></svg>',
  });

  const workIcons = [
    iconMarkup.mail,
    iconMarkup.guide,
    iconMarkup.announcement,
    '<svg aria-hidden="true" viewBox="0 0 24 24"><path d="M12 3.5 19 6v5.2c0 4.3-2.9 7.5-7 9.3-4.1-1.8-7-5-7-9.3V6l7-2.5Z"></path><path d="m9 12 2 2 4-4"></path></svg>',
    '<svg aria-hidden="true" viewBox="0 0 24 24"><path d="M4 5v14M8 5v14M12 5v14M16 5v14M20 5v14"></path></svg>',
    '<svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="9" cy="8" r="3"></circle><path d="M3.5 19v-1.5A4.5 4.5 0 0 1 8 13h2a4.5 4.5 0 0 1 4.5 4.5V19zM16 5.5a3 3 0 0 1 0 5.8M17 13h1a3 3 0 0 1 3 3v3"></path></svg>',
    '<svg aria-hidden="true" viewBox="0 0 24 24"><rect x="3.5" y="5" width="17" height="15" rx="2"></rect><path d="M7.5 3.5v3M16.5 3.5v3M3.5 9.5h17"></path></svg>',
    '<svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="10.5" cy="10.5" r="6.5"></circle><path d="m15.5 15.5 5 5"></path></svg>',
  ];

  const unitDemoPanels = Object.freeze({
    work: [
      { label: 'Cartas expedidas', today: 1, week: 2, month: 2, average: '+12%', trend: [3, 7, 5, 12, 9, 15, 13, 19] },
      { label: 'Ofícios expedidos', today: 8, week: 36, month: 148, average: '+18%', trend: [4, 7, 6, 12, 10, 16, 14, 21] },
      { label: 'Editais expedidos', today: 1, week: 3, month: 12, average: '−5%', trend: [14, 11, 13, 9, 12, 8, 10, 7] },
      { label: 'Medidas protetivas', today: 2, week: 4, month: 7, average: '+8%', trend: [3, 6, 5, 10, 8, 13, 12, 17] },
      { label: 'Guias expedidas', today: 3, week: 14, month: 52, average: '+14%', trend: [3, 5, 4, 10, 8, 14, 12, 18] },
      { label: 'Pessoas cadastradas', today: 5, week: 21, month: 87, average: '+9%', trend: [3, 4, 8, 6, 11, 10, 16, 18] },
      { label: 'Audiências cadastradas', today: 2, week: 11, month: 39, average: '−8%', trend: [15, 12, 14, 11, 13, 8, 10, 7] },
      { label: 'Consultas realizadas', today: 12, week: 58, month: 236, average: '+22%', trend: [5, 9, 7, 13, 10, 15, 13, 21] },
    ],
    flow: [214, 38, 176, 168, 142],
    flowShares: [32, 6, 26, 24, 12],
    deadlines: [6, 8, 12, 32],
    queue: {
      labels: ['01/05', '03/05', '05/05', '07/05', '08/05', '10/05', '12/05', '15/05', '17/05', '20/05', '22/05', '24/05', '25/05', '27/05', '30/05'],
      datasets: [
        { label: 'Entradas', type: 'bar', data: [42, 29, 25, 55, 31, 22, 37, 49, 34, 31, 45, 61, 40, 43, 50], color: '#8a36ec' },
        { label: 'Conclusões', type: 'bar', data: [24, 20, 28, 32, 21, 27, 30, 19, 26, 33, 22, 38, 31, 28, 35], color: '#38bd63' },
        { label: 'Saldo', type: 'line', data: [30, null, 29, null, null, 36, null, 33, null, 39, null, null, 47, null, 57], color: '#30106a', spanGaps: true, pointRadius: 3.5 },
      ],
      options: { visibleTickIndices: [0, 2, 5, 7, 9, 12, 14] },
    },
    pending: [
      { label: 'Cartas com prazo vencido', count: 4, tone: 'red', icon: 'mail' },
      { label: 'Cartas aguardando envio', count: 6, tone: 'amber', icon: 'mail' },
      { label: 'Guias aguardando expedição', count: 9, tone: 'amber', icon: 'guide' },
      { label: 'Guias aguardando envio', count: 5, tone: 'amber', icon: 'guide' },
      { label: 'Editais aguardando publicação', count: 3, tone: 'blue', icon: 'announcement' },
    ],
    agendaDays: [
      { day: 'Seg', date: '26', events: [
        { time: '09:00', title: 'Audiência de Instrução', detail: 'Presencial · Sala 01', tag: 'Audiência', tone: 'purple' },
        { time: '11:00', title: 'Audiência de Instrução', detail: 'Virtual · Link interno', tag: 'Audiência', tone: 'purple' },
        { time: '14:00', title: 'Prazo processual', detail: 'Cumprimento de expediente', tag: 'Prazo', tone: 'amber' },
        { time: '16:00', title: 'Expediente', detail: 'Envio de carta', tag: 'Expediente', tone: 'blue' },
      ] },
      { day: 'Ter', date: '27', events: [{ time: '10:00', title: 'Audiência de Instrução', detail: 'Presencial · Sala 02', tag: 'Audiência', tone: 'purple' }] },
      { day: 'Qua', date: '28', events: [{ time: '14:30', title: 'Prazo processual', detail: 'Revisão de expediente', tag: 'Prazo', tone: 'amber' }] },
      { day: 'Qui', date: '29', events: [{ time: '09:30', title: 'Audiência de Instrução', detail: 'Virtual · Link interno', tag: 'Audiência', tone: 'purple' }] },
      { day: 'Sex', date: '30', events: [{ time: '11:00', title: 'Expediente', detail: 'Envio de carta', tag: 'Expediente', tone: 'blue' }] },
      { day: 'Sáb', date: '31', events: [] },
      { day: 'Dom', date: '01', events: [] },
    ],
    unitEvolution: { labels: ['01/05', '05/05', '10/05', '15/05', '20/05', '25/05', '30/05'], current: [430, 470, 460, 520, 510, 550, 584], previous: [405, 430, 425, 455, 455, 485, 525] },
    ageing: [
      { label: 'Até 7 dias', count: 18, percent: 31, tone: 'green' },
      { label: 'De 8 a 15 dias', count: 16, percent: 28, tone: 'blue' },
      { label: 'De 16 a 30 dias', count: 12, percent: 21, tone: 'amber' },
      { label: 'Mais de 30 dias', count: 12, percent: 21, tone: 'red' },
    ],
  });

  function appendAgendaEvents(container, events) {
    if (!events.length) {
      const empty = document.createElement('p');
      empty.className = 'dashboard2-agenda-empty';
      empty.textContent = 'Nenhum compromisso neste dia.';
      container.append(empty);
      return;
    }
    const timeline = document.createElement('ol');
    timeline.className = 'dashboard2-agenda-events';
    events.forEach(event => {
      const item = document.createElement('li');
      const time = document.createElement('time');
      time.textContent = event.time;
      const details = document.createElement('span');
      details.className = 'dashboard2-agenda-event-copy';
      const title = document.createElement('strong');
      title.textContent = event.title;
      const subtitle = document.createElement('small');
      subtitle.textContent = event.detail;
      details.append(title, subtitle);
      const tag = document.createElement('span');
      tag.className = `dashboard2-agenda-tag dashboard2-agenda-tag--${event.tone}`;
      tag.textContent = event.tag;
      item.append(time, details, tag);
      timeline.append(item);
    });
    container.append(timeline);
  }

  function initDemoAgenda(container) {
    const days = document.createElement('div');
    days.className = 'dashboard2-agenda-days';
    const eventRegion = document.createElement('section');
    eventRegion.className = 'dashboard2-agenda-event-region';
    eventRegion.setAttribute('aria-live', 'polite');
    let weekStart = new Date(2025, 4, 26);
    let selectedIndex = 0;
    const shortWeekday = new Intl.DateTimeFormat('pt-BR', { weekday: 'short' });
    const shortMonth = new Intl.DateTimeFormat('pt-BR', { month: 'short' });
    const longDate = new Intl.DateTimeFormat('pt-BR', { weekday: 'long', day: 'numeric', month: 'long' });
    const dateAt = index => new Date(weekStart.getFullYear(), weekStart.getMonth(), weekStart.getDate() + index);
    const render = () => {
      days.replaceChildren();
      const week = unitDemoPanels.agendaDays.map((fixture, index) => ({ ...fixture, currentDate: dateAt(index) }));
      const range = document.getElementById('d2-agenda-range');
      if (range) range.textContent = `${week[0].currentDate.getDate()} ${shortMonth.format(week[0].currentDate)} – ${week[6].currentDate.getDate()} ${shortMonth.format(week[6].currentDate)}`;
      week.forEach((day, index) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'dashboard2-agenda-day';
        button.setAttribute('aria-pressed', String(index === selectedIndex));
        button.setAttribute('aria-label', longDate.format(day.currentDate));
        const dayName = document.createElement('span');
        dayName.textContent = shortWeekday.format(day.currentDate).replace('.', '');
        const date = document.createElement('strong');
        date.textContent = String(day.currentDate.getDate()).padStart(2, '0');
        button.append(dayName, date);
        button.addEventListener('click', () => { selectedIndex = index; render(); });
        days.append(button);
      });
      const day = week[selectedIndex];
      eventRegion.replaceChildren();
      const heading = document.createElement('header');
      heading.className = 'dashboard2-agenda-selected-day';
      const title = document.createElement('h3');
      title.textContent = longDate.format(day.currentDate);
      const count = document.createElement('span');
      count.className = 'dashboard2-agenda-count';
      count.textContent = `${day.events.length} ${day.events.length === 1 ? 'compromisso' : 'compromissos'}`;
      heading.append(title, count);
      eventRegion.append(heading);
      appendAgendaEvents(eventRegion, day.events);
    };
    const moveWeek = offset => {
      weekStart = new Date(weekStart.getFullYear(), weekStart.getMonth(), weekStart.getDate() + offset * 7);
      selectedIndex = 0;
      render();
    };
    const previousWeek = document.getElementById('d2-agenda-prev');
    const nextWeek = document.getElementById('d2-agenda-next');
    if (previousWeek) previousWeek.onclick = () => moveWeek(-1);
    if (nextWeek) nextWeek.onclick = () => moveWeek(1);
    container.replaceChildren(days, eventRegion);
    render();
  }

  function initDashboardControls() {
    const shell = document.getElementById('dashboard2');
    if (!shell || typeof shell.querySelectorAll !== 'function') return;
    const periodToggle = document.getElementById('d2-period-toggle');
    const periodMenu = document.getElementById('d2-period-menu');
    const closePeriodMenu = () => {
      if (periodMenu) periodMenu.hidden = true;
      periodToggle?.setAttribute('aria-expanded', 'false');
    };
    periodToggle?.addEventListener('click', () => {
      if (!periodMenu) return;
      periodMenu.hidden = !periodMenu.hidden;
      periodToggle.setAttribute('aria-expanded', String(!periodMenu.hidden));
      if (!periodMenu.hidden) periodMenu.querySelector('[aria-selected="true"]')?.focus();
    });
    periodMenu?.querySelectorAll('[data-days]').forEach(option => option.addEventListener('click', () => {
      selectedPeriod = Number(option.dataset.days);
      periodMenu.querySelectorAll('[data-days]').forEach(item => item.setAttribute('aria-selected', String(item === option)));
      setText('d2-period-label', `Últimos ${selectedPeriod} dias`);
      closePeriodMenu();
      if (lastUnitPayload?.visual_demo === true) {
        renderUnitMetrics(lastUnitPayload);
        renderDemoPanels(lastUnitPayload);
      }
      periodToggle?.focus();
    }));
    periodMenu?.addEventListener('keydown', event => {
      const options = [...periodMenu.querySelectorAll('[role="option"]')];
      const currentIndex = options.indexOf(document.activeElement);
      let nextIndex = currentIndex;
      if (event.key === 'ArrowDown') nextIndex = Math.min(options.length - 1, currentIndex + 1);
      else if (event.key === 'ArrowUp') nextIndex = Math.max(0, currentIndex - 1);
      else if (event.key === 'Home') nextIndex = 0;
      else if (event.key === 'End') nextIndex = options.length - 1;
      else if (event.key === 'Escape') {
        event.preventDefault();
        closePeriodMenu();
        periodToggle?.focus();
        return;
      } else if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        if (currentIndex >= 0) options[currentIndex].click();
        return;
      } else return;
      event.preventDefault();
      options[nextIndex]?.focus();
    });
    document.addEventListener('click', event => {
      if (!event.target.closest('.dashboard2-period-wrap')) closePeriodMenu();
    });
    document.getElementById('d2-layout-toggle')?.addEventListener('click', event => {
      const compact = document.getElementById('dashboard2')?.classList.toggle('is-compact') === true;
      event.currentTarget.setAttribute('aria-pressed', String(compact));
      event.currentTarget.setAttribute('aria-label', compact ? 'Usar espaçamento confortável' : 'Usar espaçamento compacto');
    });
    const customize = document.getElementById('d2-customize-toggle');
    customize?.addEventListener('click', () => {
      const active = document.getElementById('dashboard2')?.classList.toggle('is-customizing') === true;
      customize.setAttribute('aria-pressed', String(active));
      customize.querySelector('span').textContent = active ? 'Concluir' : 'Personalizar';
      document.querySelectorAll('.dashboard2-card, .dashboard2-unit-kpi').forEach(card => {
        card.draggable = active;
        card.tabIndex = active ? 0 : -1;
      });
      const status = document.getElementById('d2-customize-status');
      if (status) status.textContent = active ? 'Modo de edição. Arraste os cards ou use as setas para cima e para baixo.' : 'Personalização concluída.';
    });
    document.querySelectorAll('.dashboard2-row, .dashboard2-unit-kpis').forEach(group => {
      group.addEventListener('dragstart', event => {
        const card = event.target.closest('.dashboard2-card, .dashboard2-unit-kpi');
        if (!card || !document.getElementById('dashboard2')?.classList.contains('is-customizing')) { event.preventDefault(); return; }
        card.classList.add('is-dragging');
        event.dataTransfer?.setData('text/plain', card.id || card.className);
      });
      group.addEventListener('dragend', event => event.target.closest('.is-dragging')?.classList.remove('is-dragging'));
      group.addEventListener('dragover', event => {
        if (document.getElementById('dashboard2')?.classList.contains('is-customizing')) event.preventDefault();
      });
      group.addEventListener('drop', event => {
        if (!document.getElementById('dashboard2')?.classList.contains('is-customizing')) return;
        const source = group.querySelector('.is-dragging');
        const target = event.target.closest('.dashboard2-card, .dashboard2-unit-kpi');
        if (!source || !target || source === target) return;
        event.preventDefault();
        const sourceIndex = [...group.children].indexOf(source);
        const targetIndex = [...group.children].indexOf(target);
        group.insertBefore(source, sourceIndex < targetIndex ? target.nextSibling : target);
        const status = document.getElementById('d2-customize-status');
        if (status) status.textContent = `${source.querySelector('h2, h3')?.textContent.trim() || 'Card'} movido.`;
      });
      group.addEventListener('keydown', event => {
        if (!['ArrowUp', 'ArrowDown'].includes(event.key) || !document.getElementById('dashboard2')?.classList.contains('is-customizing')) return;
        const card = event.target.closest('.dashboard2-card, .dashboard2-unit-kpi');
        if (!card) return;
        const siblings = [...group.querySelectorAll(':scope > .dashboard2-card, :scope > .dashboard2-unit-kpi')];
        const index = siblings.indexOf(card);
        const target = siblings[index + (event.key === 'ArrowDown' ? 1 : -1)];
        if (!target) return;
        event.preventDefault();
        group.insertBefore(card, event.key === 'ArrowDown' ? target.nextSibling : target);
        card.focus();
        const status = document.getElementById('d2-customize-status');
        if (status) status.textContent = `${card.querySelector('h2, h3')?.textContent.trim() || 'Card'} reposicionado.`;
      });
    });
    document.getElementById('d2-filter-toggle')?.addEventListener('click', event => {
      const panel = document.getElementById('d2-filter-notice');
      if (!panel) return;
      panel.hidden = !panel.hidden;
      event.currentTarget.setAttribute('aria-expanded', String(!panel.hidden));
    });
    document.getElementById('d2-add-widget')?.addEventListener('click', () => document.getElementById('d2-widget-dialog')?.showModal());
    document.getElementById('d2-widget-close')?.addEventListener('click', () => document.getElementById('d2-widget-dialog')?.close());
    document.getElementById('d2-widget-dialog-done')?.addEventListener('click', () => document.getElementById('d2-widget-dialog')?.close());
  }

  function renderDemoPanels(data) {
    const shell = document.getElementById('dashboard2');
    if (!shell?.querySelectorAll) return;
    const demo = data.visual_demo === true;
    shell.querySelectorAll('.dashboard2-demo').forEach(node => { node.hidden = !demo; });
    shell.querySelectorAll('.dashboard2-card .dashboard2-unavailable').forEach(node => { node.hidden = demo; });
    const apiAlerts = document.getElementById('d2-alerts-list');
    if (apiAlerts) apiAlerts.hidden = demo;
    const personalList = shell.querySelector('.dashboard2-work-unavailable');
    const personalFootnote = shell.querySelector('.dashboard2-work-footnote');
    if (personalList) personalList.hidden = demo;
    if (personalFootnote) personalFootnote.hidden = demo;
    if (!demo) return;

    const table = document.getElementById('d2-work-demo');
    if (table) {
      window.Dashboard2Charts?.destroyAll(table);
      const columns = ['Atividade', 'Resultado', 'Tendência', 'Evolução (30 dias)'];
      const head = document.createElement('div');
      head.className = 'dashboard2-work-demo-row dashboard2-work-demo-head';
      columns.forEach(label => { const cell = document.createElement('span'); cell.textContent = label; head.append(cell); });
      table.replaceChildren(head);
      unitDemoPanels.work.forEach((item, index) => {
        const row = document.createElement('div');
        row.className = 'dashboard2-work-demo-row';
        [item.label, item.month, item.average].forEach((value, index) => {
          const cell = document.createElement('span');
          if (index === 0) {
            cell.className = 'dashboard2-work-demo-label';
            const icon = document.createElement('span');
            icon.className = 'dashboard2-work-row-icon';
            icon.setAttribute('aria-hidden', 'true');
            icon.innerHTML = workIcons[unitDemoPanels.work.indexOf(item)];
            const text = document.createElement('span');
            text.textContent = String(value);
            cell.append(icon, text);
          }
          if (index === 2) cell.className = `dashboard2-trend ${String(value).startsWith('−') ? 'is-negative' : ''}`;
          if (index !== 0) cell.textContent = index === 1 ? format(Math.round(Number(value) * selectedPeriod / 30)) : String(value);
          row.append(cell);
        });
        const sparkline = document.createElement('span');
        sparkline.className = 'dashboard2-work-sparkline';
        sparkline.setAttribute('aria-hidden', 'true');
        const canvas = document.createElement('canvas');
        canvas.id = `d2-work-sparkline-${index + 1}`;
        canvas.className = 'dashboard2-work-sparkline-chart';
        canvas.tabIndex = -1;
        canvas.setAttribute('role', 'img');
        canvas.setAttribute('aria-label', `Tendência sintética de 30 dias: ${item.label}`);
        sparkline.append(canvas);
        window.Dashboard2Charts?.render(canvas, { type: 'area', labels: item.trend.map((_, index) => `Dia ${index * 4 + 1}`), datasets: [{ label: item.label, data: item.trend, color: '#7b20e8', tension: .25, pointRadius: 0, pointHoverRadius: 4, fill: true }], options: { hideAxes: true, interactive: false } });
        row.append(sparkline);
        row.setAttribute('aria-label', `${item.label}: resultado ${format(Math.round(item.month * selectedPeriod / 30))}, variação ${item.average} no período selecionado`);
        table.append(row);
      });
    }

    shell.querySelectorAll('.dashboard2-flow-stages > span > strong').forEach((node, index) => { node.textContent = format(unitDemoPanels.flow[index]); });
    shell.querySelectorAll('.dashboard2-flow-progress > span').forEach((node, index) => { node.style.flexBasis = `${unitDemoPanels.flowShares[index]}%`; });
    const donut = document.getElementById('d2-radar-chart');
    if (donut) window.Dashboard2Charts?.render(donut, { type: 'doughnut', labels: ['Vencidos', 'Vencendo hoje', 'Próx. 48 horas', 'Próx. 7 dias'], datasets: [{ label: 'Prazos', data: unitDemoPanels.deadlines, color: '#7b20e8' }], options: { segmentColors: ['#ef4d4d', '#f5ad32', '#168df0', '#7827de'] } });

    const queueCanvas = document.getElementById('d2-queue-evolution-chart');
    if (queueCanvas) window.Dashboard2Charts?.render(queueCanvas, { type: 'barline', labels: unitDemoPanels.queue.labels, datasets: unitDemoPanels.queue.datasets, options: { ...unitDemoPanels.queue.options, yMin: 0, yMax: 80, yStep: 20, maxTicks: 7 } });

    const pending = document.getElementById('d2-demo-pending');
    if (pending) {
      pending.replaceChildren();
      unitDemoPanels.pending.forEach(item => {
        const row = document.createElement('li');
        const icon = document.createElement('span');
        icon.className = `dashboard2-pending-icon dashboard2-pending-icon--${item.tone}`;
        icon.setAttribute('aria-hidden', 'true');
        icon.innerHTML = iconMarkup[item.icon];
        const label = document.createElement('span');
        label.textContent = item.label;
        const count = document.createElement('strong');
        count.className = `dashboard2-pending-count dashboard2-pending-count--${item.tone}`;
        count.textContent = String(item.count);
        row.append(icon, label, count);
        pending.append(row);
      });
    }

    const agenda = document.getElementById('d2-agenda-demo');
    if (agenda) initDemoAgenda(agenda);

    const unitCanvas = document.getElementById('d2-unit-evolution-chart');
    if (unitCanvas) {
      window.Dashboard2Charts?.render(unitCanvas, { type: 'area', labels: unitDemoPanels.unitEvolution.labels, datasets: [{ label: 'Período atual', data: unitDemoPanels.unitEvolution.current, color: '#7b20e8', fill: true }, { label: 'Período anterior', data: unitDemoPanels.unitEvolution.previous, color: '#c9a7f3', fill: true }], options: { yMin: 350, yMax: 600, yStep: 50, maxTicks: 6 } });
    }

    const ageing = document.getElementById('d2-ageing-demo');
    if (ageing) {
      ageing.replaceChildren();
      unitDemoPanels.ageing.forEach(item => {
        const row = document.createElement('div');
        row.className = 'dashboard2-ageing-row';
        const label = document.createElement('span');
        label.textContent = item.label;
        const track = document.createElement('span');
        track.className = 'dashboard2-ageing-track';
        track.setAttribute('role', 'meter');
        track.setAttribute('aria-valuemin', '0');
        track.setAttribute('aria-valuemax', '18');
        track.setAttribute('aria-valuenow', String(item.count));
        track.setAttribute('aria-label', `${item.label}: ${item.count} pendências, ${item.percent}% do total`);
        const fill = document.createElement('i');
        fill.className = `dashboard2-ageing-fill dashboard2-ageing-fill--${item.tone}`;
        fill.style.width = `${Math.round(item.count / 18 * 49)}%`;
        track.append(fill);
        const value = document.createElement('strong');
        value.textContent = `${item.count} (${item.percent}%)`;
        row.append(label, track, value);
        ageing.append(row);
      });
    }

    const readiness = document.getElementById('d2-readiness-chart');
    if (readiness) window.Dashboard2Charts?.render(readiness, { type: 'doughnut', labels: ['Prontas', 'Pendentes'], datasets: [{ label: 'Audiências', data: [86, 14], color: '#7b20e8' }], options: { segmentColors: ['#7b20e8', '#22a875'] } });
  }

  function renderUnitMetrics(data) {
    lastUnitPayload = data;
    const demo = data.visual_demo === true;
    const lettersTitle = document.getElementById('d2-unit-letters-title');
    if (lettersTitle && !demo) lettersTitle.textContent = 'Cartas cadastradas (expedidas / recebidas)';
    const periodControl = document.getElementById('d2-period-toggle');
    if (periodControl) {
      periodControl.disabled = !demo;
      periodControl.title = demo ? 'Selecionar período dos dados sintéticos' : 'Período sem suporte no resumo de dados atual';
    }
    Object.entries(unitDemoMetrics).forEach(([key, metric]) => {
      setText(`d2-unit-${key}-value`, demo ? metric.value : null);
      const delta = document.getElementById(`d2-unit-${key}-delta`);
      const canvas = document.getElementById(`d2-unit-${key}-chart`);
      if (delta) {
        delta.textContent = demo ? metric.delta : 'Variação indisponível';
        if (demo && metric.negative) delta.dataset.negative = 'true';
        else delete delta.dataset.negative;
        if (!demo) delta.dataset.unavailable = 'true';
        else delete delta.dataset.unavailable;
      }
      if (!canvas) return;
      canvas.hidden = !demo;
      if (demo) {
        if (!window.Dashboard2Charts) throw new Error('Os gráficos do Dashboard 2 não foram carregados.');
        const scale = selectedPeriod / 30;
        const chart = { ...metric.chart, datasets: metric.chart.datasets.map(dataset => ({ ...dataset, data: dataset.data.map(value => Math.max(0, Math.round(value * scale))) })) };
        window.Dashboard2Charts.render(canvas, chart);
        const raw = metric.value.split('/').map(value => Number(value.trim()));
        const valueText = raw.length > 1
          ? raw.map(value => format(Math.round(value * scale))).join(' / ')
          : format(Math.round(raw[0] * scale));
        setText(`d2-unit-${key}-value`, valueText);
      }
    });
  }

  function addRow(container, label, value) {
    const row = document.createElement('div');
    row.className = 'dashboard2-data-row';
    const name = document.createElement('span');
    name.textContent = label;
    const count = document.createElement('strong');
    count.textContent = value === null || value === undefined ? unavailable : String(value);
    row.append(name, count);
    container.append(row);
  }

  function renderQueues(data) {
    const container = document.getElementById('d2-lotacao');
    if (!container) return;
    container.replaceChildren();
    const queues = data.setor?.conectado === true && Array.isArray(data.setor.filas) ? data.setor.filas : [];
    if (data.setor?.conectado !== true) {
      addRow(container, 'Área não disponível no perfil', null);
      return;
    }
    const visible = queues.filter(queue => ['cartas_expedidas', 'cartas_recebidas', 'guias', 'editais', 'oficios'].includes(queue.key));
    if (!visible.length) addRow(container, 'Filas operacionais retornadas', data.fila_parcial === false ? '0' : null);
    visible.forEach(queue => {
      const count = queue.error ? null : safeCount(queue.count);
      addRow(container, queue.label, count === null ? null : format(count));
    });
  }

  function renderAlerts(alerts) {
    const container = document.getElementById('d2-alerts-list');
    if (!container) return;
    container.replaceChildren();
    if (!Array.isArray(alerts)) {
      addRow(container, 'Alertas cobertos pelo resumo', null);
      return;
    }
    if (alerts.length === 0) {
      addRow(container, 'Alertas de cartas cobertos pelo resumo', '0');
      return;
    }
    alerts.forEach(alert => {
      const copy = `${alert.label || 'Alerta'} ${alert.detail || ''}`.trim();
      const value = safeCount(alert.value);
      const formatted = value === null ? null : alert.unit === 'days' ? `${format(value)} dias` : format(value);
      addRow(container, copy, formatted);
    });
  }

  function renderVolumeChart(data) {
    if (data.visual_demo === true) return;
    const canvas = document.getElementById('d2-unit-letters-chart');
    const series = data.geral?.cartas_cadastradas?.ultimos_30_dias;
    const totals = data.geral?.cartas_cadastradas;
    const labels = series?.labels, sent = series?.expedidas, received = series?.recebidas;
    const sum = values => values.reduce((total, value) => total + value, 0);
    const valid = Array.isArray(labels) && labels.length === 30
      && labels.every(label => typeof label === 'string' && label.length > 0)
      && Array.isArray(sent) && sent.length === 30 && Array.isArray(received) && received.length === 30
      && [...sent, ...received].every(value => safeCount(value) !== null)
      && safeCount(totals?.expedidas) !== null && safeCount(totals?.recebidas) !== null
      && safeCount(sum(sent)) !== null && safeCount(sum(received)) !== null
      && sum(sent) === totals.expedidas && sum(received) === totals.recebidas;
    if (!valid || !canvas || !window.Dashboard2Charts) return;
    setText('d2-unit-letters-value', `${format(totals.expedidas)} / ${format(totals.recebidas)}`);
    canvas.hidden = false;
    canvas.setAttribute('aria-label', `Cartas cadastradas nos últimos 30 dias: ${format(totals.expedidas)} expedidas e ${format(totals.recebidas)} recebidas`);
    window.Dashboard2Charts.render(canvas, { type: 'barline', labels, datasets: [
      { type: 'bar', label: 'Expedidas', data: sent, color: '#7b20e8' },
      { type: 'bar', label: 'Recebidas', data: received, color: '#38bd63' },
    ], options: { hideAxes: true, groupedBars: true, barPercentage: .7, categoryPercentage: .72 } });
  }

  async function load() {
    const error = document.getElementById('dashboard2-error');
    setLoading(true);
    try {
      const response = await fetch('/api/dashboard/resumo-v2.php', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
      const data = await response.json();
      if (!response.ok) throw new Error(data.error || 'Não foi possível carregar os indicadores.');

      renderUnitMetrics(data);
      renderDemoPanels(data);
      renderVolumeChart(data);

      const offices = data.geral?.oficios_cadastrados?.ano;
      const cartorio = safeCount(offices?.cartorio);
      const gabinete = safeCount(offices?.gabinete);
      setText('d2-offices', cartorio === null || gabinete === null ? null : format(cartorio + gabinete));

      const totalQueues = safeCount(data.geral?.tarefas_abertas);
      setText('d2-queues', data.fila_parcial === false && totalQueues !== null ? format(totalQueues) : null);
      // The legacy contract covers D0..D+7 and uses CURDATE; the approved card needs D0..D+6 in America/Bahia.
      renderQueues(data);
      renderAlerts(data.alertas);
    } catch (cause) {
      if (error) {
        error.textContent = cause?.message || 'Não foi possível carregar os indicadores.';
        error.hidden = false;
      }
      if (typeof window !== 'undefined') window.Dashboard2Charts?.destroyAll(document.getElementById('dashboard2'));
      Object.keys(unitDemoMetrics).forEach(key => {
        setText(`d2-unit-${key}-value`, null);
        setText(`d2-unit-${key}-delta`, null);
        const canvas = document.getElementById(`d2-unit-${key}-chart`);
        if (canvas) canvas.hidden = true;
      });
      ['d2-letters', 'd2-offices', 'd2-queues'].forEach(id => setText(id, null));
      ['d2-lotacao', 'd2-alerts-list'].forEach(id => {
        const container = document.getElementById(id);
        if (container) { container.replaceChildren(); addRow(container, 'Dados', null); }
      });
    } finally { setLoading(false); }
  }

  setLoading(true);
  initExpandableCards();
  initDashboardControls();
  document.addEventListener('DOMContentLoaded', load);
})();
