(() => {
  'use strict';

  const unavailable = 'Indisponível';
  const setText = (id, value) => {
    const node = document.getElementById(id);
    if (node) node.textContent = value === null || value === undefined ? unavailable : String(value);
  };
  const safeCount = value => Number.isSafeInteger(value) && value >= 0 ? value : null;
  const safeSignedCount = value => Number.isSafeInteger(value) ? value : null;
  const format = value => new Intl.NumberFormat('pt-BR').format(value);
  let expandedCard = null;
  let previousFocus = null;
  let lastUnitPayload = null;
  let selectedPeriod = 30;
  let latestLoad = 0;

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
    edicts: { value: '12', delta: '↓ −5%', negative: true, chart: { type: 'line', labels: ['1', '6', '11', '16', '21', '26', '30'], datasets: [{ label: 'Editais cadastrados', data: [1, 3, 2, 5, 3, 6, 4], color: '#7b20e8', tension: 0, pointRadius: 0 }], options: { hideAxes: true } } },
    protection: { value: '7', delta: '↑ +8%', negative: false, chart: { type: 'bar', labels: ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun'], datasets: [{ label: 'Medidas protetivas cadastradas', data: [1, 1, 2, 1, 1, 1], color: '#6726e5' }], options: { hideAxes: true } } },
    guides: { value: '52', delta: '↑ +14%', negative: false, chart: { type: 'area', labels: ['1', '6', '11', '16', '21', '26'], datasets: [{ label: 'Guias expedidas', data: [6, 11, 9, 15, 14, 21], color: '#7b20e8', fill: true, pointRadius: 0 }], options: { hideAxes: true } } },
    hearings: { value: '39', delta: '↓ −8%', negative: true, chart: { type: 'line', labels: ['1', '6', '11', '16', '21', '26'], datasets: [{ label: 'Audiências cadastradas', data: [7, 9, 8, 12, 10, 15], color: '#7b20e8', stepped: true, pointRadius: 0 }], options: { hideAxes: true } } },
  };

  // Preserve the approved micro-chart shapes while keeping every bucket tied to
  // exact source rows. No interpolation or sampling discards activity counts.
  function bucketSeries(labels, values, bucketCount, identifiedPartial = false) {
    if (!Array.isArray(labels) || !Array.isArray(values) || labels.length !== values.length
      || !Number.isInteger(bucketCount) || bucketCount < 1 || bucketCount > values.length) return null;
    const buckets = [];
    for (let bucket = 0; bucket < bucketCount; bucket++) {
      const start = Math.floor(bucket * values.length / bucketCount);
      const end = Math.floor((bucket + 1) * values.length / bucketCount);
      const rawValues = values.slice(start, end);
      if (!rawValues.length || rawValues.some(value => value !== null && safeCount(value) === null)) return null;
      const known = rawValues.filter(value => value !== null);
      const knownTotal = known.reduce((sum, value) => sum + value, 0);
      const total = rawValues.some(value => value === null)
        ? (identifiedPartial && knownTotal > 0 ? knownTotal : null) : knownTotal;
      if (total !== null && safeCount(total) === null) return null;
      const first = String(labels[start]);
      const last = String(labels[end - 1]);
      buckets.push({ label: start === end - 1 ? first : `${first}–${last}`, value: total });
    }
    return { labels: buckets.map(bucket => bucket.label), values: buckets.map(bucket => bucket.value) };
  }

  function bucketLastSeries(labels, values, bucketCount) {
    if (!Array.isArray(labels) || !Array.isArray(values) || labels.length !== values.length
      || !Number.isInteger(bucketCount) || bucketCount < 1 || bucketCount > values.length) return null;
    const buckets = [];
    for (let bucket = 0; bucket < bucketCount; bucket += 1) {
      const start = Math.floor(bucket * values.length / bucketCount);
      const end = Math.floor((bucket + 1) * values.length / bucketCount);
      const windowValues = values.slice(start, end);
      if (!windowValues.length || windowValues.some(value => value !== null && safeSignedCount(value) === null)) return null;
      const lastKnown = [...windowValues].reverse().find(value => value !== null);
      buckets.push({ label: start === end - 1 ? String(labels[start]) : `${labels[start]}–${labels[end - 1]}`, value: lastKnown ?? null });
    }
    return { labels: buckets.map(bucket => bucket.label), values: buckets.map(bucket => bucket.value) };
  }

  const iconMarkup = Object.freeze({
    mail: '<svg aria-hidden="true" viewBox="0 0 24 24"><rect x="3.5" y="5.5" width="17" height="13" rx="2"></rect><path d="m4.5 7 7.5 5.5L19.5 7"></path></svg>',
    guide: '<svg aria-hidden="true" viewBox="0 0 24 24"><path d="M5 3.5h10l4 4V20H5z"></path><path d="M15 3.5v4h4M8 12h8M8 15.5h6"></path></svg>',
    announcement: '<svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3.5 10v4h3l8 4V6l-8 4h-3ZM14.5 8l3-2M14.5 16l3 2"></path><path d="M17.5 9.5a4 4 0 0 1 0 5"></path></svg>',
    document: '<svg aria-hidden="true" viewBox="0 0 24 24"><path d="M5 3.5h10l4 4V20H5z"></path><path d="M15 3.5v4h4M8 12h8M8 15.5h8"></path></svg>',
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
      { label: 'Cartas expedidas', today: 1, week: 2, month: 2, comparison: '+12%' },
      { label: 'Ofícios expedidos', today: 8, week: 36, month: 148, comparison: '+18%' },
      { label: 'Editais expedidos', today: 1, week: 3, month: 12, comparison: '−5%' },
      { label: 'Medidas protetivas', today: 2, week: 4, month: 7, comparison: '+8%' },
      { label: 'Guias expedidas', today: 3, week: 14, month: 52, comparison: '+14%' },
      { label: 'Pessoas cadastradas', today: 5, week: 21, month: 87, comparison: '+9%' },
      { label: 'Audiências cadastradas', today: 2, week: 11, month: 39, comparison: '−8%' },
      { label: 'Consultas realizadas', today: 12, week: 58, month: 236, comparison: '+22%' },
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

  // The details panel is mounted on the document body so the agenda's scrolling
  // container and the dashboard's card overflow cannot clip it.
  let agendaDetailsPanel = null;
  let agendaDetailsTrigger = null;
  let agendaDetailsTimer = null;
  let suppressAgendaFocus = false;

  function closeAgendaDetails() {
    if (agendaDetailsTimer) clearTimeout(agendaDetailsTimer);
    if (agendaDetailsTrigger) agendaDetailsTrigger.setAttribute('aria-expanded', 'false');
    if (agendaDetailsPanel) agendaDetailsPanel.hidden = true;
    agendaDetailsTrigger = null;
  }

  function scheduleAgendaDetailsClose() {
    agendaDetailsTimer = setTimeout(() => {
      if (!agendaDetailsPanel?.contains(document.activeElement) && document.activeElement !== agendaDetailsTrigger) closeAgendaDetails();
    }, 180);
  }

  function agendaText(value) {
    return typeof value === 'string' && value.trim() ? value.trim() : 'Indisponível';
  }

  function agendaList(value) {
    if (!Array.isArray(value)) return 'Indisponível';
    return value.length ? value.map(item => typeof item === 'string' ? item : '').filter(Boolean).join(' · ') || 'Indisponível' : 'Nenhum';
  }

  function appendAgendaField(parent, label, value) {
    if (typeof value !== 'string' || !value.trim() || value.trim() === 'Indisponível') return;
    const row = document.createElement('div');
    row.className = 'dashboard2-agenda-detail-field';
    const name = document.createElement('strong');
    name.textContent = `${label}: `;
    const content = document.createElement('span');
    content.textContent = value;
    row.append(name, content);
    parent.append(row);
  }

  function agendaDetailSection(parent, title, icon) {
    const section = document.createElement('section');
    section.className = 'dashboard2-agenda-detail-section';
    const heading = document.createElement('h4');
    const symbol = document.createElement('span');
    symbol.className = 'dashboard2-agenda-section-icon';
    symbol.setAttribute('aria-hidden', 'true');
    symbol.textContent = icon;
    heading.append(symbol, document.createTextNode(title));
    section.append(heading);
    parent.append(section);
    return section;
  }

  function agendaFulfilment(value) {
    const text = agendaText(value);
    const normalized = text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim().replace(/[_-]/g, ' ');
    let kind = 'unknown';
    if (/^(cumprido|cumprida|concluido|concluida)$/.test(normalized)) kind = 'done';
    else if (/^(nao cumprido|nao cumprida)$/.test(normalized)) kind = 'not-done';
    else if (/^(pendente|aguardando|a cumprir)$/.test(normalized)) kind = 'pending';
    else if (/^(parcial|parcialmente cumprido|parcialmente cumprida)$/.test(normalized)) kind = 'partial';
    return { text, kind, icon: { done: '✓', 'not-done': '!', pending: '!', partial: '◐', unknown: '?' }[kind] };
  }

  function appendAgendaPeople(section, list, isParty) {
    if (!Array.isArray(list) || !list.length) {
      const empty = document.createElement('p');
      empty.className = 'dashboard2-agenda-detail-empty';
      empty.textContent = !Array.isArray(list) ? 'Informação indisponível' : 'Nenhum registro';
      section.append(empty);
      return;
    }
    const entries = document.createElement('ul');
    entries.className = 'dashboard2-agenda-people';
    list.forEach(person => {
      const row = document.createElement('li');
      const icon = document.createElement('span');
      icon.className = 'dashboard2-agenda-person-icon';
      icon.setAttribute('aria-hidden', 'true');
      icon.textContent = isParty ? '♙' : '♟';
      const copy = document.createElement('span');
      copy.className = 'dashboard2-agenda-person-copy';
      const name = document.createElement('strong');
      name.textContent = agendaText(person?.nome);
      copy.append(name);
      if (isParty) {
        const role = document.createElement('small');
        role.textContent = agendaText(person?.papel);
        copy.append(role);
      }
      row.append(icon, copy);
      if (isParty) {
        const state = agendaFulfilment(person?.cumprimento);
        const badge = document.createElement('span');
        badge.className = `dashboard2-agenda-fulfilment dashboard2-agenda-fulfilment--${state.kind}`;
        badge.setAttribute('aria-label', `Cumprimento: ${state.text}`);
        const symbol = document.createElement('span');
        symbol.setAttribute('aria-hidden', 'true');
        symbol.textContent = state.icon;
        badge.append(symbol, document.createTextNode(state.text));
        row.append(badge);
      }
      entries.append(row);
    });
    section.append(entries);
  }

  function showAgendaDetails(event, trigger) {
    if (agendaDetailsTimer) clearTimeout(agendaDetailsTimer);
    if (!agendaDetailsPanel) {
      agendaDetailsPanel = document.createElement('aside');
      agendaDetailsPanel.className = 'dashboard2-agenda-details';
      agendaDetailsPanel.id = 'd2-agenda-details';
      agendaDetailsPanel.setAttribute('role', 'region');
      agendaDetailsPanel.setAttribute('aria-label', 'Detalhes da audiência');
      agendaDetailsPanel.addEventListener('mouseenter', () => clearTimeout(agendaDetailsTimer));
      agendaDetailsPanel.addEventListener('mouseleave', () => { scheduleAgendaDetailsClose(); });
      agendaDetailsPanel.addEventListener('keydown', e => { if (e.key === 'Escape') { const previous = agendaDetailsTrigger; closeAgendaDetails(); suppressAgendaFocus = true; previous?.focus(); } });
      document.body.append(agendaDetailsPanel);
    }
    if (agendaDetailsTrigger && agendaDetailsTrigger !== trigger) agendaDetailsTrigger.setAttribute('aria-expanded', 'false');
    agendaDetailsTrigger = trigger;
    trigger.setAttribute('aria-expanded', 'true');
    agendaDetailsPanel.replaceChildren();
    const header = document.createElement('header');
    const heading = document.createElement('h3');
    heading.textContent = 'Detalhes da audiência';
    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'dashboard2-agenda-details-close';
    close.setAttribute('aria-label', 'Fechar detalhes da audiência');
    close.textContent = '×';
    close.addEventListener('click', () => { closeAgendaDetails(); suppressAgendaFocus = true; trigger.focus(); });
    header.append(heading, close);
    agendaDetailsPanel.append(header);
    const process = event.processo?.sigilo === 'publico' ? event.processo : null;
    const confidential = event.processo?.sigilo === 'sigiloso' ? 'Sigiloso' : process ? 'Não sigiloso' : 'Indisponível';
    const fields = agendaDetailSection(agendaDetailsPanel, 'Detalhes', '◇');
    appendAgendaField(fields, 'Processo', agendaText(process?.numero));
    appendAgendaField(fields, 'Classe processual', agendaText(process?.classe));
    appendAgendaField(fields, 'Sigilo', confidential);
    appendAgendaField(fields, 'Assuntos', agendaList(process?.assuntos));
    appendAgendaField(fields, 'Prioridades', agendaList(process?.prioridades));
    appendAgendaField(fields, 'Audiência', agendaText(event.title));
    appendAgendaField(fields, 'Status', agendaText(event.tag));
    const info = process ? event.detalhes : null;
    appendAgendaPeople(agendaDetailSection(agendaDetailsPanel, 'Alocados', '♙'), info?.alocados, false);
    appendAgendaPeople(agendaDetailSection(agendaDetailsPanel, 'Partes', '♧'), info?.partes, true);
    agendaDetailsPanel.hidden = false;
    const rect = trigger.getBoundingClientRect();
    const width = Math.min(420, window.innerWidth - 24);
    const left = rect.right + width + 12 <= window.innerWidth ? rect.right + 8 : Math.max(12, rect.left - width - 8);
    agendaDetailsPanel.style.left = `${left}px`;
    agendaDetailsPanel.style.top = `${Math.max(12, Math.min(rect.top, window.innerHeight - agendaDetailsPanel.offsetHeight - 12))}px`;
  }

  function appendAgendaEvents(container, events) {
    closeAgendaDetails();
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
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'dashboard2-agenda-event';
      button.setAttribute('aria-expanded', 'false');
      button.setAttribute('aria-controls', 'd2-agenda-details');
      const time = document.createElement('time');
      time.textContent = event.time;
      const details = document.createElement('span');
      details.className = 'dashboard2-agenda-event-copy';
      const process = event.processo?.sigilo === 'publico' ? event.processo : null;
      const title = document.createElement('strong');
      title.textContent = process?.numero || event.title;
      const meta = document.createElement('span');
      meta.className = 'dashboard2-agenda-event-meta';
      const tags = [];
      if (typeof event.title === 'string' && event.title.trim()) tags.push(event.title.trim());
      if (typeof process?.classe === 'string' && process.classe.trim()) tags.push(`Classe: ${process.classe.trim()}`);
      if (event.processo?.sigilo === 'sigiloso') tags.push('Sigiloso');
      else if (event.processo?.sigilo === 'publico') tags.push('Não sigiloso');
      const assuntos = Array.isArray(process?.assuntos) ? process.assuntos.filter(item => typeof item === 'string' && item.trim()) : [];
      const prioridades = Array.isArray(process?.prioridades) ? process.prioridades.filter(item => typeof item === 'string' && item.trim()) : [];
      if (assuntos.length) tags.push(`Assuntos: ${agendaList(assuntos)}`);
      if (prioridades.length) tags.push(`Prioridades: ${agendaList(prioridades)}`);
      tags.forEach(value => {
        const chip = document.createElement('span');
        chip.textContent = value;
        meta.append(chip);
      });
      details.append(title, meta);
      const tag = document.createElement('span');
      tag.className = 'dashboard2-agenda-tag';
      if (typeof event.tag === 'string' && event.tag.trim()) {
        tag.textContent = event.tag.trim();
        button.append(time, details, tag);
      } else {
        button.append(time, details);
      }
      button.addEventListener('mouseenter', () => { if (window.innerWidth > 600 && window.matchMedia('(hover: hover)').matches) showAgendaDetails(event, button); });
      button.addEventListener('mouseleave', () => { scheduleAgendaDetailsClose(); });
      button.addEventListener('focus', () => { if (suppressAgendaFocus) { suppressAgendaFocus = false; return; } if (button.matches(':focus-visible')) showAgendaDetails(event, button); });
      button.addEventListener('blur', e => { if (!agendaDetailsPanel?.contains(e.relatedTarget)) scheduleAgendaDetailsClose(); });
      button.addEventListener('click', () => { showAgendaDetails(event, button); agendaDetailsPanel.querySelector('button').focus(); });
      button.addEventListener('keydown', e => { if (e.key === 'Escape') closeAgendaDetails(); });
      item.append(button);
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

  function renderRealAgenda(agenda) {
    const container = document.getElementById('d2-agenda-demo');
    const unavailableNode = document.getElementById('d2-agenda');
    const navigation = document.querySelector('.dashboard2-agenda-week-nav');
    if (!container || !unavailableNode) return;
    const days = agenda?.disponivel === true && agenda?.escopo === 'audiencias_ativas_na_unidade' ? agenda.dias : null;
    const valid = Array.isArray(days) && days.length === 7
      && days.every(day => /^\d{4}-\d{2}-\d{2}$/.test(day?.data || '') && Array.isArray(day.eventos)
        && day.eventos.every(event => /^\d{2}:\d{2}$/.test(event.time || '') && typeof event.title === 'string' && event.title.length > 0
          && typeof event.detail === 'string' && typeof event.tag === 'string'))
      && agenda.inicio === days[0]?.data && agenda.fim === days[6]?.data
      && days.every((day, index) => Date.parse(`${day.data}T00:00:00Z`) === Date.parse(`${days[0].data}T00:00:00Z`) + index * 86400000)
      && safeCount(agenda.total) !== null
      && days.reduce((total, day) => total + day.eventos.length, 0) === agenda.total;
    if (!valid) {
      container.hidden = true;
      unavailableNode.hidden = false;
      if (navigation) navigation.hidden = true;
      return;
    }

    const shortWeekday = new Intl.DateTimeFormat('pt-BR', { weekday: 'short', timeZone: 'America/Bahia' });
    const longDate = new Intl.DateTimeFormat('pt-BR', { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'America/Bahia' });
    const asDate = value => new Date(`${value}T12:00:00-03:00`);
    const selectedIndex = Math.max(0, days.findIndex(day => day.data === agenda.inicio));
    const list = document.createElement('div');
    list.className = 'dashboard2-agenda-days';
    const region = document.createElement('section');
    region.className = 'dashboard2-agenda-event-region';
    region.setAttribute('aria-live', 'polite');
    const renderSelected = index => {
      list.replaceChildren();
      days.forEach((day, dayIndex) => {
        const date = asDate(day.data);
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'dashboard2-agenda-day';
        button.setAttribute('aria-pressed', String(dayIndex === index));
        button.setAttribute('aria-label', `${longDate.format(date)}; ${day.eventos.length} ${day.eventos.length === 1 ? 'audiência' : 'audiências'}`);
        const name = document.createElement('span');
        name.textContent = shortWeekday.format(date).replace('.', '');
        const dateLabel = document.createElement('strong');
        dateLabel.textContent = String(date.getDate()).padStart(2, '0');
        button.append(name, dateLabel);
        button.addEventListener('click', () => renderSelected(dayIndex));
        list.append(button);
      });
      const selected = days[index];
      region.replaceChildren();
      const header = document.createElement('header');
      header.className = 'dashboard2-agenda-selected-day';
      const title = document.createElement('h3');
      title.textContent = longDate.format(asDate(selected.data));
      const count = document.createElement('span');
      count.className = 'dashboard2-agenda-count';
      count.textContent = `${selected.eventos.length} ${selected.eventos.length === 1 ? 'audiência' : 'audiências'}`;
      header.append(title, count);
      region.append(header);
      appendAgendaEvents(region, selected.eventos);
    };
    renderSelected(selectedIndex);
    container.replaceChildren(list, region);
    container.hidden = false;
    unavailableNode.hidden = true;
    if (navigation) navigation.hidden = true;
  }

  function initLayoutEditor(shell) {
    const customize = document.getElementById('d2-customize-toggle');
    const reset = document.getElementById('d2-layout-reset');
    const instructions = document.getElementById('d2-layout-instructions');
    const status = document.getElementById('d2-customize-status');
    const groups = [...shell.querySelectorAll('.dashboard2-unit-kpis, .dashboard2-row-primary, .dashboard2-row-secondary')];
    const original = groups.map(group => [...group.children].filter(card => card.matches('.dashboard2-card, .dashboard2-unit-kpi')));
    const storageKey = shell.dataset.layoutKey ? `dashboard2-layout-v1:${shell.dataset.layoutKey}` : null;
    const announce = message => { if (status) status.textContent = message; };
    const id = card => card.querySelector('h2[id], h3[id]')?.id || '';
    const name = card => card.querySelector('h2, h3')?.textContent.trim() || 'Card';
    const columnCount = group => Math.max(1, getComputedStyle(group).gridTemplateColumns.split(/\s+/).length);
    const size = (card, axis) => Number(card.dataset[axis]) || (axis === 'rows' && (card.matches('.dashboard2-work') || card.parentElement?.matches('.dashboard2-row-secondary')) ? 2 : 1);
    const rowHeight = group => {
      const style = getComputedStyle(group);
      const resolved = parseFloat(style.gridTemplateRows.split(/\s+/)[0]);
      const minimum = parseFloat(style.gridAutoRows.match(/[\d.]+/)?.[0]);
      return Number.isFinite(resolved) && resolved > 0 ? resolved : Number.isFinite(minimum) && minimum > 0 ? minimum : 90;
    };
    const setSize = (card, col, row) => {
      card.dataset.cols = String(col); card.dataset.rows = String(row);
      card.style.setProperty('--d2-card-cols', col); card.style.setProperty('--d2-card-rows', row);
      card.style.setProperty('--d2-effective-cols', Math.min(col, columnCount(card.parentElement)));
    };
    const syncSpans = () => groups.forEach(group => {
      const columns = columnCount(group);
      [...group.children].filter(card => id(card)).forEach(card => card.style.setProperty('--d2-effective-cols', Math.min(size(card, 'cols'), columns)));
    });
    window.addEventListener('resize', syncSpans);
    const save = () => {
      shell.classList.add('has-custom-layout');
      if (!storageKey) { announce('Layout alterado, mas não foi possível identificá-lo para salvar.'); return false; }
      try {
        const layout = groups.map(group => [...group.children].filter(card => id(card)).map(card => ({ id: id(card), cols: size(card, 'cols'), rows: size(card, 'rows') })));
        localStorage.setItem(storageKey, JSON.stringify(layout));
        return true;
      } catch (_) { announce('Layout alterado nesta página, mas o navegador não permitiu salvá-lo.'); return false; }
    };
    if (storageKey) {
      try {
        const saved = JSON.parse(localStorage.getItem(storageKey) || 'null');
        if (Array.isArray(saved) && saved.length === original.length && saved.every((items, index) => {
          const expected = original[index].map(id);
          return Array.isArray(items) && items.length === expected.length && new Set(items.map(item => item?.id)).size === expected.length
            && items.every(item => expected.includes(item?.id) && Number.isInteger(item.cols) && item.cols >= 1 && item.cols <= 6 && Number.isInteger(item.rows) && item.rows >= 1 && item.rows <= 3);
        })) {
          saved.forEach((items, index) => items.forEach(item => {
            const card = original[index].find(candidate => id(candidate) === item.id);
            setSize(card, item.cols, item.rows); groups[index].append(card);
          }));
          shell.classList.add('has-custom-layout');
          syncSpans();
        }
      } catch (_) { /* Dados inválidos ou armazenamento indisponível: mantém o layout original. */ }
    }
    customize?.addEventListener('click', () => {
      const active = shell.classList.toggle('is-customizing');
      customize.setAttribute('aria-pressed', String(active));
      customize.querySelector('span').textContent = active ? 'Concluir' : 'Personalizar';
      if (reset) reset.hidden = !active;
      if (instructions) instructions.hidden = !active;
      syncSpans();
      announce(active ? 'Modo de edição. Mova e redimensione os cards dentro de cada faixa.' : 'Personalização concluída.');
    });
    reset?.addEventListener('click', () => {
      original.forEach((cards, index) => cards.forEach(card => {
        groups[index].append(card); delete card.dataset.cols; delete card.dataset.rows;
        card.style.removeProperty('--d2-card-cols'); card.style.removeProperty('--d2-card-rows');
        card.style.removeProperty('--d2-effective-cols');
      }));
      shell.classList.remove('has-custom-layout');
      try { if (storageKey) localStorage.removeItem(storageKey); } catch (_) { announce('Não foi possível remover o layout salvo neste navegador.'); return; }
      announce('Layout original restaurado.');
    });
    original.forEach((cards, groupIndex) => cards.forEach(card => {
      const group = groups[groupIndex];
      const move = document.createElement('button');
      move.type = 'button'; move.className = 'dashboard2-layout-handle dashboard2-move-handle';
      move.setAttribute('aria-label', `Mover ${name(card)} dentro desta faixa`);
      move.setAttribute('aria-describedby', 'd2-layout-instructions'); move.textContent = '⠿';
      const resize = document.createElement('button');
      resize.type = 'button'; resize.className = 'dashboard2-layout-handle dashboard2-resize-handle';
      resize.setAttribute('aria-label', `Redimensionar ${name(card)}; setas ajustam largura e altura`);
      resize.setAttribute('aria-describedby', 'd2-layout-instructions'); resize.textContent = '↘';
      card.append(move, resize);
      const moveCard = direction => {
        const siblings = [...group.children].filter(item => id(item));
        const index = siblings.indexOf(card), target = siblings[index + direction];
        if (!target) return false;
        group.insertBefore(card, direction > 0 ? target.nextSibling : target);
        if (save()) announce(`${name(card)} movido dentro da faixa.`); return true;
      };
      move.addEventListener('keydown', event => {
        if (!['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'].includes(event.key)) return;
        event.preventDefault(); moveCard(['ArrowUp', 'ArrowLeft'].includes(event.key) ? -1 : 1); move.focus();
      });
      resize.addEventListener('keydown', event => {
        if (!['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'].includes(event.key)) return;
        event.preventDefault();
        const col = Math.max(1, Math.min(columnCount(group), size(card, 'cols') + (event.key === 'ArrowRight' ? 1 : event.key === 'ArrowLeft' ? -1 : 0)));
        const row = Math.max(1, Math.min(3, size(card, 'rows') + (event.key === 'ArrowDown' ? 1 : event.key === 'ArrowUp' ? -1 : 0)));
        setSize(card, col, row); if (save()) announce(`${name(card)}: ${col} colunas e ${row} linhas.`);
      });
      [move, resize].forEach(handle => {
        let gesture = null;
        handle.addEventListener('pointerdown', event => {
          if (!shell.classList.contains('is-customizing') || event.button !== 0) return;
          event.preventDefault(); handle.setPointerCapture(event.pointerId);
          gesture = { x: event.clientX, y: event.clientY, cols: size(card, 'cols'), rows: size(card, 'rows'), changed: false };
        });
        handle.addEventListener('pointermove', event => {
          if (!gesture || !handle.hasPointerCapture(event.pointerId)) return;
          if (handle === move) {
            const target = document.elementFromPoint(event.clientX, event.clientY)?.closest('.dashboard2-card, .dashboard2-unit-kpi');
            if (!target || target.parentElement !== group || target === card) return;
            const siblings = [...group.children];
            group.insertBefore(card, siblings.indexOf(card) < siblings.indexOf(target) ? target.nextSibling : target);
            gesture.changed = true;
            // Mover o nó pode liberar a captura de toque antes de pointerup.
            if (save()) announce(`${name(card)} movido dentro da faixa.`);
          } else {
            const columns = columnCount(group), cell = group.getBoundingClientRect().width / columns;
            const col = Math.max(1, Math.min(columns, gesture.cols + Math.round((event.clientX - gesture.x) / cell)));
            const row = Math.max(1, Math.min(3, gesture.rows + Math.round((event.clientY - gesture.y) / rowHeight(group))));
            if (col !== size(card, 'cols') || row !== size(card, 'rows')) { setSize(card, col, row); gesture.changed = true; }
          }
        });
        const finish = () => {
          if (gesture?.changed && save()) announce(`${name(card)} ${handle === move ? 'movido' : 'redimensionado'} dentro da faixa.`);
          gesture = null;
        };
        handle.addEventListener('pointerup', finish); handle.addEventListener('pointercancel', finish);
      });
    }));
  }

  function initWidgetCatalog(shell) {
    const dialog = document.getElementById('d2-widget-dialog');
    const list = document.getElementById('d2-widget-list');
    const status = document.getElementById('d2-customize-status');
    if (!dialog || !list) return;

    const widgets = [...shell.querySelectorAll('.dashboard2-unit-kpi, .dashboard2-card')];
    const hiddenKeys = new Set();
    const storageKey = shell.dataset.layoutKey ? `dashboard2-widgets-v1:${shell.dataset.layoutKey}` : null;
    if (storageKey) {
      try {
        const saved = JSON.parse(localStorage.getItem(storageKey) || '{}');
        if (Array.isArray(saved.hidden)) saved.hidden.forEach(key => { if (typeof key === 'string') hiddenKeys.add(key); });
      } catch (_) {}
    }

    const persist = () => {
      if (!storageKey) return false;
      try {
        localStorage.setItem(storageKey, JSON.stringify({ hidden: [...hiddenKeys] }));
        return true;
      } catch (_) { return false; }
    };
    const announce = message => { if (status) status.textContent = message; };
    const options = widgets.map(widget => {
      const heading = widget.querySelector('h2, h3');
      const headingCopy = heading?.cloneNode(true);
      headingCopy?.querySelectorAll('br').forEach(lineBreak => lineBreak.replaceWith(' '));
      const title = (headingCopy?.textContent || '').replace(/\s+/g, ' ').trim() || 'Widget';
      const headingId = widget.getAttribute('aria-labelledby') || heading?.id || widget.id || title;
      const key = `${widget.matches('.dashboard2-unit-kpi') ? 'kpi' : 'card'}:${headingId}`;
      widget.dataset.dashboard2WidgetKey = key;
      widget.hidden = hiddenKeys.has(key);

      const option = document.createElement('label');
      option.className = 'dashboard2-widget-option';
      option.dataset.widgetKey = key;
      const checkbox = document.createElement('input');
      checkbox.type = 'checkbox';
      checkbox.checked = !widget.hidden;
      checkbox.setAttribute('aria-label', `Exibir ${title}`);
      const name = document.createElement('span');
      name.textContent = title;
      checkbox.addEventListener('change', () => {
        widget.hidden = !checkbox.checked;
        if (checkbox.checked) hiddenKeys.delete(key);
        else hiddenKeys.add(key);
        const saved = persist();
        announce(`${title} ${checkbox.checked ? 'adicionado ao' : 'ocultado no'} painel.${saved ? '' : ' A preferência não foi salva neste navegador.'}`);
      });
      option.append(checkbox, name);
      return option;
    });
    list.replaceChildren(...options);

    document.getElementById('d2-widget-reset')?.addEventListener('click', () => {
      hiddenKeys.clear();
      widgets.forEach(widget => { widget.hidden = false; });
      list.querySelectorAll('input[type="checkbox"]').forEach(input => { input.checked = true; });
      const saved = persist();
      announce(`Todos os ${widgets.length} widgets foram restaurados.${saved ? '' : ' A preferência não foi salva neste navegador.'}`);
    });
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
      } else {
        load(selectedPeriod);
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
    initWidgetCatalog(shell);
    initLayoutEditor(shell);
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
    if (demo) { const realReadiness = document.getElementById('d2-readiness-real'); if (realReadiness) realReadiness.hidden = true; }
    shell.querySelectorAll('.dashboard2-demo').forEach(node => { node.hidden = !demo; });
    shell.querySelectorAll('.dashboard2-card .dashboard2-unavailable').forEach(node => { node.hidden = demo; });
    const realPending = document.getElementById('d2-pending-real');
    if (realPending) realPending.hidden = demo;
    const personalList = shell.querySelector('.dashboard2-work-unavailable');
    const personalFootnote = shell.querySelector('.dashboard2-work-footnote');
    if (personalList) personalList.hidden = demo;
    if (personalFootnote) personalFootnote.hidden = demo;
    if (!demo) return;

    const table = document.getElementById('d2-work-demo');
    if (table) {
      window.Dashboard2Charts?.destroyAll(table);
      const columns = ['Atividade', 'Resultado', 'Comparativo'];
      const head = document.createElement('div');
      head.className = 'dashboard2-work-demo-row dashboard2-work-demo-head';
      columns.forEach(label => { const cell = document.createElement('span'); cell.textContent = label; head.append(cell); });
      table.replaceChildren(head);
      unitDemoPanels.work.forEach((item, index) => {
        const row = document.createElement('div');
        row.className = 'dashboard2-work-demo-row';
        [item.label, item.month, item.comparison].forEach((value, index) => {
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
          if (index === 2) cell.className = `dashboard2-work-comparison ${String(value).startsWith('−') ? 'is-negative' : ''}`;
          if (index !== 0) cell.textContent = index === 1 ? format(Math.round(Number(value) * selectedPeriod / 30)) : String(value);
          row.append(cell);
        });
        row.setAttribute('aria-label', `${item.label}: resultado sintético ${format(Math.round(item.month * selectedPeriod / 30))}, comparação sintética ${item.comparison} com a média de colegas`);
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

  function renderWorkMetrics(data) {
    const container = document.getElementById('d2-work-real');
    const fallback = document.querySelector('.dashboard2-work-unavailable');
    const footnote = document.querySelector('.dashboard2-work-footnote');
    if (!container || data.visual_demo === true) return;
    const work = data.usuario?.dashboard2;
    const periodDays = data.periodo_dias;
    const rows = [
      ['cartas_expedidas', 'Cartas expedidas'],
      ['oficios_expedidos', 'Ofícios expedidos'],
      ['editais_expedidos', 'Editais expedidos'],
      ['medidas_cejusc_cadastradas', 'Medidas protetivas cadastradas'],
      ['guias_expedidas', 'Guias expedidas'],
      ['pessoas_cadastradas', 'Pessoas cadastradas'],
      ['audiencias_cadastradas', 'Audiências cadastradas'],
      ['consultas_realizadas', 'Consultas realizadas'],
    ];
    if (![7, 30, 90].includes(periodDays) || work?.periodo_dias !== periodDays || !work.metricas) return;

    const validSeries = series => {
      if (!Array.isArray(series?.labels) || series.labels.length !== periodDays
        || !Array.isArray(series.values) || series.values.length !== periodDays
        || !series.labels.every(label => typeof label === 'string' && label.length > 0)
        || !series.values.every(value => value === null || safeCount(value) !== null)) return false;
      const coveredTotal = series.values.reduce((sum, value) => sum + (value ?? 0), 0);
      return series.total === null || (safeCount(series.total) !== null && coveredTotal === series.total);
    };
    const partialCoverageFor = key => {
      const series = work.metricas[key];
      return validSeries(series) && safeCount(series.total) !== null
        && series?.complete === false
        && ((series.identified_partial === true && series.total > 0)
          || (typeof series.coverage_started_at === 'string' && !Number.isNaN(new Date(series.coverage_started_at).getTime())));
    };
    const guideCoverage = work.metricas.guias_expedidas;
    const peopleCoverage = work.metricas.pessoas_cadastradas;
    const partialGuideCoverage = partialCoverageFor('guias_expedidas');
    const partialPeopleCoverage = partialCoverageFor('pessoas_cadastradas');
    const partialConsultCoverage = partialCoverageFor('consultas_realizadas');
    const partialOperationalCoverage = ['cartas_expedidas', 'oficios_expedidos', 'editais_expedidos']
      .some(partialCoverageFor);
    const operationalCoverageStartedAt = ['cartas_expedidas', 'oficios_expedidos', 'editais_expedidos']
      .map(key => work.metricas[key]?.coverage_started_at)
      .find(value => typeof value === 'string' && !Number.isNaN(new Date(value).getTime()));
    const sourceDescriptions = {
      cartas_expedidas: 'Cartas: envio concluído, atribuído a quem confirmou a etapa.',
      oficios_expedidos: 'Ofícios: envio concluído no Cartório ou emissão concluída no Gabinete.',
      editais_expedidos: 'Editais: publicação concluída, atribuída a quem confirmou a etapa.',
      medidas_cejusc_cadastradas: 'Medidas protetivas: cadastro registrado em CEJUSC.',
      guias_expedidas: 'Guias: etapa de expedição concluída no histórico de tarefas.',
      pessoas_cadastradas: 'Pessoas: cadastros atribuídos ao usuário quando a autoria é identificável.',
      audiencias_cadastradas: 'Audiências: pauta cadastrada pelo usuário.',
      consultas_realizadas: 'Consultas: buscas e fichas registradas; pode haver falhas de telemetria.',
    };
    const formatCoverageDate = value => new Intl.DateTimeFormat('pt-BR', {
      timeZone: 'America/Bahia', day: '2-digit', month: '2-digit', year: 'numeric',
    }).format(new Date(value));
    const usable = rows.some(([key]) => {
      const series = work.metricas[key];
      return validSeries(series) && safeCount(series.total) !== null
        && (!['cartas_expedidas', 'oficios_expedidos', 'editais_expedidos', 'guias_expedidas', 'pessoas_cadastradas'].includes(key)
          || series.complete === true || (key === 'guias_expedidas' ? partialGuideCoverage
            : key === 'pessoas_cadastradas' ? partialPeopleCoverage : partialCoverageFor(key)));
    });
    if (!usable) return;

    window.Dashboard2Charts?.destroyAll(container);
    const columns = ['Atividade', 'Resultado', 'Comparativo'];
    const head = document.createElement('div');
    head.className = 'dashboard2-work-demo-row dashboard2-work-demo-head';
    columns.forEach(label => { const cell = document.createElement('span'); cell.textContent = label; head.append(cell); });
    container.replaceChildren(head);
    rows.forEach(([key, label], index) => {
      const series = work.metricas[key];
      const available = validSeries(series) && safeCount(series.total) !== null
        && (!['cartas_expedidas', 'oficios_expedidos', 'editais_expedidos', 'guias_expedidas', 'pessoas_cadastradas'].includes(key)
          || series.complete === true || (key === 'guias_expedidas' ? partialGuideCoverage
            : key === 'pessoas_cadastradas' ? partialPeopleCoverage : partialCoverageFor(key)));
      const row = document.createElement('div');
      row.className = 'dashboard2-work-demo-row';

      const activity = document.createElement('span');
      activity.className = 'dashboard2-work-demo-label';
      const icon = document.createElement('span');
      icon.className = 'dashboard2-work-row-icon';
      icon.setAttribute('aria-hidden', 'true');
      icon.innerHTML = workIcons[index];
      const name = document.createElement('span');
      name.textContent = label;
      activity.append(icon, name);
      row.append(activity);

      const value = document.createElement('strong');
      value.title = sourceDescriptions[key] || label;
      const identifiedPartial = available && series.identified_partial === true && series.complete === false;
      const partialCoverage = available && (['cartas_expedidas', 'oficios_expedidos', 'editais_expedidos', 'guias_expedidas', 'pessoas_cadastradas', 'consultas_realizadas'].includes(key))
        && series.complete === false && (identifiedPartial || (typeof series.coverage_started_at === 'string'
          && !Number.isNaN(new Date(series.coverage_started_at).getTime())));
      value.textContent = available ? `${identifiedPartial || partialCoverage ? '≥ ' : ''}${format(series.total)}` : unavailable;
      const coverageLabel = partialCoverage && typeof series.coverage_started_at === 'string' && !Number.isNaN(new Date(series.coverage_started_at).getTime()) ? formatCoverageDate(series.coverage_started_at) : null;
      if (partialCoverage) {
        const coverageNote = document.createElement('small');
        coverageNote.className = 'dashboard2-work-coverage-note';
        coverageNote.textContent = identifiedPartial ? 'mínimo identificado' : `registro desde ${coverageLabel}`;
        value.append(coverageNote);
      }
      row.append(value);

      const comparison = work.comparativo_unidade?.[key];
      const comparisonCoverageComplete = !['cartas_expedidas', 'oficios_expedidos', 'editais_expedidos', 'guias_expedidas', 'pessoas_cadastradas', 'consultas_realizadas'].includes(key)
        || series?.complete === true;
      const comparisonAvailable = comparisonCoverageComplete && comparison?.disponivel === true
        && Number.isInteger(comparison.percentual);
      const comparisonCell = document.createElement('span');
      if (comparisonAvailable) {
        const percentage = comparison.percentual;
        comparisonCell.className = `dashboard2-work-comparison${percentage < 0 ? ' is-negative' : ''}`;
        comparisonCell.textContent = `${percentage > 0 ? '+' : ''}${String(percentage).replace('-', '−')}%`;
        comparisonCell.title = 'Diferença percentual em relação à média dos usuários que registraram essa atividade no período.';
        comparisonCell.setAttribute('aria-label', `${percentage > 0 ? 'acima' : percentage < 0 ? 'abaixo' : 'igual'} à média dos usuários que registraram essa atividade em ${Math.abs(percentage)} por cento`);
      } else {
        comparisonCell.className = 'dashboard2-work-comparison-unavailable';
        comparisonCell.textContent = unavailable;
        comparisonCell.setAttribute('aria-label', 'Comparativo indisponível: fonte incompleta ou nenhum outro usuário com atividade registrada para essa comparação.');
      }
      row.append(comparisonCell);

      const measureDescription = !available
        ? `${unavailable} nos últimos ${periodDays} dias`
        : partialCoverage
          ? (identifiedPartial ? `Pelo menos ${format(series.total)} nos últimos ${periodDays} dias; histórico incompleto${key === 'pessoas_cadastradas' ? '; cadastros sem autoria e registros excluídos não são contabilizados' : ''}${coverageLabel ? `; trilha nova desde ${coverageLabel}` : ''}` : `${format(series.total)} nos últimos ${periodDays} dias; registro parcial, cobertura iniciada em ${coverageLabel}`)
          : `${format(series.total)} nos últimos ${periodDays} dias`;
      const comparisonDescription = comparisonAvailable
        ? `comparação com a média dos demais usuários que registraram a atividade ${comparison.percentual > 0 ? 'acima' : comparison.percentual < 0 ? 'abaixo' : 'igual'} em ${Math.abs(comparison.percentual)} por cento`
        : `comparativo ${unavailable}`;
      row.setAttribute('aria-label', `${label}: ${measureDescription}; ${comparisonDescription}`);
      container.append(row);
    });
    container.hidden = false;
    if (fallback) fallback.hidden = true;
    if (footnote) {
      const partialNotes = [
        partialGuideCoverage ? (guideCoverage.identified_partial === true ? 'Guias: mínimo de movimentações identificadas; histórico incompleto' : `Guias: histórico disponível desde ${formatCoverageDate(guideCoverage.coverage_started_at)}`) : '',
        partialPeopleCoverage ? (peopleCoverage.identified_partial === true ? 'Pessoas: mínimo de cadastros identificados; cadastros sem autoria e registros excluídos não são contabilizados' : `Pessoas: autoria rastreável desde ${formatCoverageDate(peopleCoverage.coverage_started_at)}`) : '',
        partialConsultCoverage ? (typeof work.metricas.consultas_realizadas.coverage_started_at === 'string' && !Number.isNaN(new Date(work.metricas.consultas_realizadas.coverage_started_at).getTime()) ? `Consultas e buscas registradas desde ${formatCoverageDate(work.metricas.consultas_realizadas.coverage_started_at)}; pode haver falhas de registro` : 'Consultas: mínimo identificado; pode haver falhas de registro') : '',
        partialOperationalCoverage ? `Cartas, ofícios e editais: conclusões operacionais registradas desde ${operationalCoverageStartedAt ? formatCoverageDate(operationalCoverageStartedAt) : 'o início da trilha'}; período anterior sem cobertura.` : '',
      ].filter(Boolean);
      const coverageText = partialNotes.length ? ` ${partialNotes.join('. ')}; dias anteriores sem cobertura.` : '';
      footnote.textContent = `Cada linha usa a fonte que corresponde à atividade: cadastro identificado ou etapa operacional concluída.${coverageText} Comparativo percentual com a média dos colegas ativos da mesma instituição que compartilham setor e função compatíveis e registraram a atividade no período. O cálculo usa apenas percentuais agregados; fontes incompletas permanecem indisponíveis.`;
      footnote.hidden = false;
    }
  }

  function renderUnitMetrics(data) {
    lastUnitPayload = data;
    const demo = data.visual_demo === true;
    const days = demo ? selectedPeriod : data.periodo_dias;
    if ([7, 30, 90].includes(days)) {
      document.querySelectorAll?.('.dashboard2-unit-period').forEach(node => { node.textContent = `Últimos ${days} dias`; });
    }
    const lettersTitle = document.getElementById('d2-unit-letters-title');
    if (lettersTitle && !demo) {
      lettersTitle.textContent = 'Cartas expedidas / recebidas';
      lettersTitle.setAttribute('aria-label', 'Cartas expedidas e recebidas cadastradas');
      lettersTitle.title = 'Cartas expedidas e recebidas cadastradas';
    }
    const protectionTitle = document.getElementById('d2-unit-protection-title');
    if (protectionTitle && !demo) {
      protectionTitle.textContent = 'Protetivas (CEJUSC)';
      protectionTitle.setAttribute('aria-label', 'Medidas protetivas cadastradas no CEJUSC');
      protectionTitle.title = 'Medidas protetivas cadastradas no CEJUSC';
    }
    const periodControl = document.getElementById('d2-period-toggle');
    if (periodControl) {
      periodControl.disabled = false;
      periodControl.title = demo ? 'Selecionar período dos dados sintéticos' : 'Selecionar período dos indicadores disponíveis';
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

  function renderPending(pending) {
    const container = document.getElementById('d2-pending-list');
    if (!container) return;
    container.replaceChildren();
    const items = pending?.escopo === 'cartorio' && pending?.itens && typeof pending.itens === 'object' && !Array.isArray(pending.itens)
      ? pending.itens : null;
    const scope = document.querySelector('.dashboard2-pending-scope');
    if (scope) scope.textContent = pending?.escopo_prazos === 'cartas_expedidas_e_recebidas'
      ? 'Escopo: cartório; prazos vencidos incluem cartas expedidas e recebidas aguardando cumprimento.'
      : 'Escopo: cartório; prazos de cartas indisponíveis.';
    const rows = [
      ['cartas_prazos_vencidos', 'Cartas com prazo vencido', 'mail'],
      ['cartas_expedidas_envio', 'Cartas aguardando envio', 'mail'],
      ['guias_expedicao', 'Guias aguardando expedição', 'guide'],
      ['guias_envio', 'Guias aguardando envio', 'guide'],
      ['editais_publicacao', 'Editais aguardando certificação', 'announcement'],
      ['oficios_envio', 'Ofícios aguardando envio', 'document'],
      ['oficios_juntada', 'Ofício aguardando juntada de termo de envio', 'document'],
    ];
    rows.forEach(([key, label, icon]) => {
      const detail = items ? pending?.detalhes?.[key] || {} : {};
      const guideCoverage = items && ['guias_expedicao', 'guias_envio'].includes(key) ? pending?.cobertura_guias : null;
      const minimumKey = key === 'guias_expedicao' ? 'expedicao_minimo' : 'envio_minimo';
      const minimum = safeCount(guideCoverage?.[minimumKey]);
      const unknownGuides = safeCount(guideCoverage?.desconhecidas);
      const partialCount = safeCount(items?.[key]) === null && guideCoverage?.completa === false && unknownGuides !== null && unknownGuides > 0 && minimum !== null;
      // O serviço agrega expedidas e recebidas em cumprimento e só envia
      // um número quando ambas as fontes de prazo estão íntegras.
      const count = partialCount ? minimum : safeCount(items?.[key]);
      const ageCoverage = detail.tempo_fila_cobertura;
      const age = ['completa', 'parcial'].includes(ageCoverage) ? safeCount(detail.tempo_fila_dias) : null;
      const lateDays = key === 'cartas_prazos_vencidos' ? safeCount(detail.atraso_maximo_dias) : null;
      const deadline = key === 'cartas_prazos_vencidos' ? null : Number.isInteger(detail.prazo_dias) ? detail.prazo_dias : null;
      const rank = n => n >= 10 ? 4 : n >= 7 ? 3 : n >= 5 ? 2 : n >= 3 ? 1 : 0;
      const ageRank = n => n >= 30 ? 4 : n >= 15 ? 3 : n >= 7 ? 2 : n >= 3 ? 1 : 0;
      const deadlineRank = n => n < 0 ? 4 : n <= 3 ? 3 : n <= 7 ? 2 : n <= 15 ? 1 : 0;
      const levels = ['roxo', 'verde', 'amarelo', 'laranja', 'vermelho'];
      const priorityLabels = ['Baixo', 'Normal', 'Atenção', 'Alto', 'Crítico'];
      const scores = [];
      if (count !== null && count > 0) scores.push(rank(count));
      if (count !== 0 && age !== null) scores.push(ageRank(age));
      if (count !== 0 && deadline !== null) scores.push(deadlineRank(deadline));
      if (key === 'cartas_prazos_vencidos' && count > 0) scores.push(4);
      const priority = scores.length ? Math.max(...scores) : null;
      const coverage = count !== null && !partialCount && age !== null && detail.tempo_fila_cobertura === 'completa' && deadline !== null;
      const row = document.createElement('tr');
      // Use the highest urgency level proven by any available criterion; missing
      // age/deadline data makes the level a lower bound, not an unknown color.
      const knownPriority = priority !== null;
      const priorityIsPartial = knownPriority && !coverage && priority < 4;
      row.className = `dashboard2-pending-row dashboard2-pending-row--${knownPriority ? levels[priority] : 'unknown'}`;
      const nameCell = document.createElement('td');
      const nameWrap = document.createElement('div');
      nameWrap.className = 'dashboard2-pending-name';
      const pictogram = document.createElement('span');
      pictogram.className = 'dashboard2-pending-icon';
      pictogram.setAttribute('aria-hidden', 'true');
      pictogram.innerHTML = iconMarkup[icon];
      const nameText = document.createElement('span');
      const name = document.createElement('span');
      name.textContent = label;
      const badge = document.createElement('span');
      badge.className = `dashboard2-pending-priority dashboard2-pending-priority--${knownPriority ? levels[priority] : 'unknown'}`;
      badge.textContent = count === 0 && !partialCount ? 'Sem pendências' : priority === null ? 'Urgência indisponível' : priorityIsPartial ? `No mínimo ${priorityLabels[priority].toLocaleLowerCase('pt-BR')} · dados parciais` : priorityLabels[priority];
      nameText.append(name, badge);
      nameWrap.append(pictogram, nameText);
      nameCell.append(nameWrap);
      const countCell = document.createElement('td');
      countCell.setAttribute('data-label', 'Quantidade');
      const value = document.createElement('strong');
      value.className = count === null ? 'dashboard2-pending-unavailable' : 'dashboard2-pending-table-count';
      value.textContent = count === null ? unavailable : partialCount ? `≥ ${format(count)}` : format(count);
      if (partialCount) value.setAttribute('aria-label', `Pelo menos ${format(count)}; ${format(unknownGuides)} guias com situação desconhecida`);
      countCell.append(value);
      if (partialCount) {
        const note = document.createElement('small');
        note.className = 'dashboard2-pending-count-note';
        note.textContent = 'dados parciais';
        countCell.append(note);
      }
      const ageCell = document.createElement('td');
      ageCell.setAttribute('data-label', 'Tempo na fila');
      if (count === 0 && !partialCount) ageCell.textContent = '—';
      else if (age === null && lateDays === null) ageCell.textContent = unavailable;
      else {
        const ageIcon = document.createElement('span');
        ageIcon.className = 'dashboard2-pending-calendar';
        ageIcon.setAttribute('aria-hidden', 'true');
        ageIcon.innerHTML = '<svg viewBox="0 0 24 24"><rect x="3.5" y="5.5" width="17" height="15" rx="2"></rect><path d="M7.5 3.5v4M16.5 3.5v4M3.5 10h17"></path></svg>';
        const ageText = document.createElement('span');
        const ageParts = [];
        if (age !== null) ageParts.push(`${ageCoverage === 'parcial' ? 'Pelo menos: ' : 'Mais antiga: '}${format(age)} ${age === 1 ? 'dia' : 'dias'} na etapa${ageCoverage === 'parcial' ? ' · dados parciais' : ''}`);
        if (lateDays !== null && lateDays > 0) ageParts.push(`Atraso máximo: ${format(lateDays)} ${lateDays === 1 ? 'dia' : 'dias'}`);
        ageText.textContent = ageParts.join(' · ');
        ageCell.append(ageIcon, ageText);
      }
      const ownerCell = document.createElement('td');
      ownerCell.setAttribute('data-label', 'Responsável');
      const owners = Array.isArray(detail.responsaveis) ? detail.responsaveis.filter(person => person && typeof person.nome === 'string' && person.nome.trim()) : [];
      if (count === 0 && !partialCount) ownerCell.textContent = '—';
      else if (!owners.length) ownerCell.textContent = unavailable;
      else owners.forEach((person, index) => {
        if (index) ownerCell.append(document.createTextNode(', '));
        const owner = document.createElement('span');
        owner.className = person.proprio === true ? 'dashboard2-pending-owner dashboard2-pending-owner--self' : 'dashboard2-pending-owner';
        const nameParts = person.nome.trim().split(/\s+/u);
        const shortName = nameParts.length === 1 ? nameParts[0] : `${nameParts[0]} ${nameParts[nameParts.length - 1]}`;
        const avatar = document.createElement('span');
        avatar.className = 'dashboard2-pending-avatar';
        avatar.setAttribute('aria-hidden', 'true');
        avatar.textContent = (nameParts[0][0] + (nameParts.length === 1 ? '' : nameParts[nameParts.length - 1][0])).toLocaleUpperCase('pt-BR');
        const ownerName = document.createElement('span');
        ownerName.textContent = shortName;
        owner.append(avatar, ownerName);
        if (person.proprio === true) {
          const selfBadge = document.createElement('span');
          selfBadge.className = 'dashboard2-pending-self-badge';
          selfBadge.textContent = 'Você';
          owner.append(selfBadge);
        }
        ownerCell.append(owner);
        if (person.proprio === true) row.classList.add('is-own');
      });
      row.append(nameCell, countCell, ageCell, ownerCell);
      container.append(row);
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
      // A lista vazia também ocorre quando a fonte de um alerta está indisponível.
      addRow(container, 'Nenhum alerta retornado; cobertura das fontes', null);
      return;
    }
    const suspendedDeadlineAlerts = new Set(['prazos_proximos', 'cumprimento_expedido_excedido']);
    let suspended = false;
    alerts.forEach(alert => {
      if (suspendedDeadlineAlerts.has(alert?.key)) { suspended = true; return; }
      if (!alert || typeof alert !== 'object') return;
      const copy = `${alert.label || 'Alerta'} ${alert.detail || ''}`.trim();
      const value = safeCount(alert.value);
      const formatted = value === null ? null : alert.unit === 'days' ? `${format(value)} dias` : format(value);
      addRow(container, copy, formatted);
    });
    if (suspended) addRow(container, 'Alertas de prazo em verificação', null);
  }

  function renderVolumeChart(data) {
    if (data.visual_demo === true) return;
    const canvas = document.getElementById('d2-unit-letters-chart');
    const series = data.geral?.cartas_cadastradas?.periodo;
    const periodDays = data.periodo_dias;
    const labels = series?.labels, sent = series?.expedidas, received = series?.recebidas;
    const sum = values => values.reduce((total, value) => total + value, 0);
    const valid = [7, 30, 90].includes(periodDays) && Array.isArray(labels) && labels.length === periodDays
      && labels.every(label => typeof label === 'string' && label.length > 0)
      && Array.isArray(sent) && sent.length === periodDays && Array.isArray(received) && received.length === periodDays
      && [...sent, ...received].every(value => safeCount(value) !== null)
      && safeCount(sum(sent)) !== null && safeCount(sum(received)) !== null
      && Number.isInteger(sum(sent)) && Number.isInteger(sum(received));
    if (!valid || !canvas || !window.Dashboard2Charts) return;
    const bucketCount = periodDays === 7 ? 7 : periodDays === 30 ? 6 : 9;
    const expedidas = bucketSeries(labels, sent, bucketCount);
    const recebidasEmBalde = bucketSeries(labels, received, bucketCount);
    if (!expedidas || !recebidasEmBalde) return;
    setText('d2-unit-letters-value', `${format(sum(sent))} / ${format(sum(received))}`);
    canvas.hidden = false;
    canvas.setAttribute('aria-label', `Últimos ${periodDays} dias: ${format(sum(sent))} cartas expedidas e ${format(sum(received))} cartas recebidas cadastradas`);
    window.Dashboard2Charts.render(canvas, { type: 'barline', labels: expedidas.labels, datasets: [
      { type: 'bar', label: 'Expedidas', data: expedidas.values, color: '#7b20e8' },
      { type: 'bar', label: 'Recebidas cadastradas', data: recebidasEmBalde.values, color: '#38bd63' },
    ], options: { hideAxes: true, groupedBars: true, barPercentage: .7, categoryPercentage: .72 } });
  }

  function renderOfficesChart(data) {
    if (data.visual_demo === true) return;
    const canvas = document.getElementById('d2-unit-offices-chart');
    const series = data.geral?.oficios_cadastrados?.periodo;
    const periodDays = data.periodo_dias;
    const labels = series?.labels, cartorio = series?.cartorio, gabinete = series?.gabinete, totals = series?.totais;
    const sum = values => values.reduce((total, value) => total + value, 0);
    const valid = [7, 30, 90].includes(periodDays) && Array.isArray(labels) && labels.length === periodDays && labels.every(label => typeof label === 'string' && label.length > 0)
      && Array.isArray(cartorio) && cartorio.length === periodDays && Array.isArray(gabinete) && gabinete.length === periodDays
      && [...cartorio, ...gabinete].every(value => safeCount(value) !== null)
      && safeCount(totals?.cartorio) !== null && safeCount(totals?.gabinete) !== null
      && safeCount(sum(cartorio)) !== null && safeCount(sum(gabinete)) !== null
      && sum(cartorio) === totals.cartorio && sum(gabinete) === totals.gabinete;
    if (!valid || !canvas || !window.Dashboard2Charts) return;
    const daily = cartorio.map((value, index) => value + gabinete[index]);
    const buckets = bucketSeries(labels, daily, periodDays === 7 ? 7 : periodDays === 30 ? 6 : 9);
    const total = totals.cartorio + totals.gabinete;
    if (!buckets || safeCount(total) === null || daily.some(value => safeCount(value) === null)) return;
    setText('d2-unit-offices-value', format(total));
    canvas.hidden = false;
    canvas.setAttribute('aria-label', `Últimos ${periodDays} dias: ${format(total)} ofícios expedidos, ${format(totals.cartorio)} do cartório e ${format(totals.gabinete)} do gabinete`);
    window.Dashboard2Charts.render(canvas, { type: 'bar', labels: buckets.labels, datasets: [
      { label: 'Ofícios expedidos', data: buckets.values, color: '#7b20e8' },
    ], options: { hideAxes: true } });
  }

  function renderDailyUnitChart(data, { metric, key, label, type, color = '#7b20e8', bucketCount = null, datasetOptions = {} }) {
    if (data.visual_demo === true) return;
    const canvas = document.getElementById(`d2-unit-${key}-chart`);
    const series = data.geral?.[metric]?.periodo;
    const periodDays = data.periodo_dias;
    const labels = series?.labels, values = series?.values;
    const valid = [7, 30, 90].includes(periodDays) && Array.isArray(labels) && labels.length === periodDays && labels.every(label => typeof label === 'string' && label.length > 0)
      && Array.isArray(values) && values.length === periodDays && values.every(value => safeCount(value) !== null)
      && safeCount(series?.total) !== null;
    if (!valid || !canvas || !window.Dashboard2Charts) return;
    const total = values.reduce((sum, value) => sum + value, 0);
    if (safeCount(total) === null || total !== series.total) return;
    const buckets = bucketSeries(labels, values, bucketCount || (periodDays === 7 ? 7 : periodDays === 30 ? 6 : 9));
    if (!buckets) return;
    setText(`d2-unit-${key}-value`, format(total));
    canvas.hidden = false;
    canvas.setAttribute('aria-label', `Últimos ${periodDays} dias: ${format(total)} ${label.toLowerCase()}, agrupados em ${buckets.labels.length} faixas sequenciais`);
    window.Dashboard2Charts.render(canvas, { type, labels: buckets.labels, datasets: [
      { label, data: buckets.values, color, ...datasetOptions },
    ], options: { hideAxes: true } });
  }

  function renderProtectionMonthlyChart(data) {
    if (data.visual_demo === true) return;
    const canvas = document.getElementById('d2-unit-protection-chart');
    const value = document.getElementById('d2-unit-protection-value');
    const metric = data.geral?.medidas_cejusc_cadastradas;
    const recent = metric?.periodo;
    const monthly = metric?.ultimos_6_meses;
    const periodDays = data.periodo_dias;
    const validPeriod = [7, 30, 90].includes(periodDays) && Array.isArray(recent?.labels) && recent.labels.length === periodDays
      && Array.isArray(recent?.values) && recent.values.length === periodDays
      && recent.values.every(value => safeCount(value) !== null)
      && safeCount(recent?.total) !== null
      && recent.values.reduce((sum, value) => sum + value, 0) === recent.total;
    const validMonthly = Array.isArray(monthly?.labels) && monthly.labels.length === 6
      && monthly.labels.every(label => typeof label === 'string' && label.length > 0)
      && Array.isArray(monthly?.values) && monthly.values.length === 6
      && monthly.values.every(value => safeCount(value) !== null)
      && safeCount(monthly?.total) !== null
      && monthly.values.reduce((sum, value) => sum + value, 0) === monthly.total;
    if (!canvas || !window.Dashboard2Charts) return;
    window.Dashboard2Charts.destroyAll(canvas);
    canvas.hidden = true;
    document.getElementById('d2-unit-protection-chart-data-table')?.remove?.();
    if (value) setText('d2-unit-protection-value', validPeriod ? format(recent.total) : null);
    if (!validPeriod || !validMonthly) {
      canvas.setAttribute('aria-label', !validPeriod
        ? 'Dados de medidas protetivas indisponíveis para o período selecionado.'
        : 'Evolução mensal indisponível: a série histórica não passou na validação.');
      return;
    }
    canvas.hidden = false;
    canvas.setAttribute('aria-label', `Evolução mensal nos últimos seis meses: ${format(monthly.total)} medidas protetivas cadastradas no CEJUSC. O total do card corresponde aos últimos ${periodDays} dias.`);
    window.Dashboard2Charts.render(canvas, { type: 'bar', labels: monthly.labels, datasets: [
      { label: 'Medidas protetivas cadastradas no CEJUSC', data: monthly.values, color: '#22a875' },
    ], options: { hideAxes: true } });
  }

  function renderLetterDeadlineRadar(data) {
    if (data.visual_demo === true) return;
    const body = document.getElementById('d2-radar-real');
    const unavailableNode = document.getElementById('d2-radar-unavailable');
    if (body) { body.hidden = true; window.Dashboard2Charts?.destroyAll(body); }
    ['d2-radar-total', 'd2-radar-overdue', 'd2-radar-today', 'd2-radar-48h', 'd2-radar-week'].forEach(id => setText(id, null));
    const staleCanvas = document.getElementById('d2-radar-real-chart');
    const maxDelayNode = document.getElementById('d2-radar-max-overdue');
    body?.querySelector?.('.dashboard2-donut')?.removeAttribute('hidden');
    body?.querySelector?.('.dashboard2-radar-partial-note')?.remove?.();
    if (maxDelayNode) { maxDelayNode.hidden = true; maxDelayNode.textContent = ''; }
    if (staleCanvas) { staleCanvas.hidden = true; staleCanvas.setAttribute('aria-label', 'Dados de prazos indisponíveis.'); }
    document.getElementById('d2-radar-real-chart-data-table')?.remove?.();
    if (unavailableNode) { unavailableNode.hidden = false; unavailableNode.textContent = 'Prazos de cartas indisponíveis neste resumo.'; }

    const geral = data.geral || {};
    const candidates = [
      geral.radar_prazos_cartas,
      geral.radar_prazos_cartas_expedidas,
    ];
    const metric = candidates.find(item => {
      if (item?.disponivel !== true || !['cartas_expedidas_e_recebidas', 'cartas_expedidas'].includes(item?.escopo)) return false;
      const counts = [item.vencidos, item.vence_hoje, item.proximas_48_horas, item.apos_48_horas_ate_7_dias];
      const total = safeCount(item.total_monitorado);
      const upcoming = safeCount(item.proximos_7_dias);
      const sum = counts.every(value => safeCount(value) !== null) ? counts.reduce((value, count) => value + count, 0) : null;
      return total !== null && sum === total && (upcoming === null || upcoming === counts[1] + counts[2] + counts[3]);
    });
    if (!body || !unavailableNode || !staleCanvas || !window.Dashboard2Charts) return;
    if (!metric) {
      const overdueOnly = geral.radar_prazos_cartas;
      const overdueCount = overdueOnly?.vencidos_disponivel === true
        && overdueOnly.cobertura_vencidos === 'completa'
        ? safeCount(overdueOnly.vencidos) : null;
      if (overdueCount === null) return;
      const scope = body.querySelector?.('.dashboard2-radar-scope');
      if (scope) scope.textContent = overdueOnly.escopo === 'cartas_expedidas'
        ? 'Prazos vencidos de cartas expedidas'
        : 'Prazos vencidos de cartas expedidas e recebidas';
      setText('d2-radar-total', '—');
      const values = [overdueCount, null, null, null];
      const ids = ['d2-radar-overdue', 'd2-radar-today', 'd2-radar-48h', 'd2-radar-week'];
      values.forEach((value, index) => {
        const target = document.getElementById(ids[index]);
        if (!target) return;
        target.replaceChildren();
        target.textContent = value === null ? unavailable : format(value);
      });
      if (maxDelayNode) { maxDelayNode.hidden = true; maxDelayNode.textContent = ''; }
      staleCanvas.hidden = true;
      staleCanvas.setAttribute('aria-label', 'Somente a quantidade de cartas vencidas tem cobertura completa; outras faixas indisponíveis.');
      body.querySelector?.('.dashboard2-donut')?.setAttribute('hidden', '');
      if (scope) {
        const note = document.createElement('small');
        note.className = 'dashboard2-radar-partial-note';
        note.textContent = 'Quantidade vencida confirmada; demais faixas indisponíveis.';
        scope.after(note);
      }
      unavailableNode.hidden = true;
      body.hidden = false;
      return;
    }

    const counts = [metric.vencidos, metric.vence_hoje, metric.proximas_48_horas, metric.apos_48_horas_ate_7_dias];
    const total = safeCount(metric.total_monitorado);
    const upcoming = safeCount(metric.proximos_7_dias);
    const sum = counts.every(value => safeCount(value) !== null) ? counts.reduce((value, count) => value + count, 0) : null;
    if (total === null || sum === null || sum !== total
      || (upcoming !== null && upcoming !== counts[1] + counts[2] + counts[3])) return;

    if (total === 0) {
      unavailableNode.textContent = 'Nenhum prazo vencido ou previsto para os próximos sete dias.';
      return;
    }

    const names = ['Vencidos', 'Vencendo hoje', 'Próximas 48 horas', 'Após 48 horas até 7 dias'];
    const ids = ['d2-radar-overdue', 'd2-radar-today', 'd2-radar-48h', 'd2-radar-week'];
    counts.forEach((count, index) => {
      const target = document.getElementById(ids[index]);
      if (!target) return;
      target.textContent = format(count);
      let percentage = target.querySelector?.('small');
      if (!percentage) { percentage = document.createElement('small'); target.append(percentage); }
      percentage.textContent = `(${format(Math.round(count / total * 100))}%)`;
    });
    setText('d2-radar-total', format(total));
    const scope = body.querySelector?.('.dashboard2-radar-scope');
    if (scope) scope.textContent = metric.escopo === 'cartas_expedidas'
      ? 'Prazos de cartas expedidas'
      : 'Prazos de cartas expedidas e recebidas';
    const deadlineCounts = data.setor?.prazos_vencidos;
    const deadlineAges = data.setor?.prazos_vencidos_dias;
    const outgoingOverdue = safeCount(deadlineCounts?.expedidas);
    const receivedOverdue = safeCount(deadlineCounts?.recebidas);
    let maximumDelay = null;
    if (metric.escopo === 'cartas_expedidas' && outgoingOverdue === counts[0]) maximumDelay = safeCount(deadlineAges?.expedidas);
    else if (metric.escopo === 'cartas_expedidas_e_recebidas' && outgoingOverdue !== null && receivedOverdue !== null
      && outgoingOverdue + receivedOverdue === counts[0]) {
      const outgoingMax = safeCount(deadlineAges?.expedidas);
      const receivedMax = safeCount(deadlineAges?.recebidas);
      if (outgoingOverdue === 0 && receivedOverdue === 0) maximumDelay = 0;
      else if ((outgoingOverdue === 0 || outgoingMax !== null) && (receivedOverdue === 0 || receivedMax !== null)) {
        maximumDelay = Math.max(outgoingOverdue === 0 ? 0 : outgoingMax, receivedOverdue === 0 ? 0 : receivedMax);
      }
    }
    if (maxDelayNode && maximumDelay !== null && maximumDelay > 0) {
      maxDelayNode.textContent = `Atraso máximo: ${format(maximumDelay)} ${maximumDelay === 1 ? 'dia' : 'dias'}`;
      maxDelayNode.hidden = false;
    }
    staleCanvas.hidden = false;
    staleCanvas.setAttribute('aria-label', `${format(total)} prazos de cartas: ${counts.map((count, index) => `${names[index]} ${format(count)}`).join(', ')}.`);
    unavailableNode.hidden = true;
    body.hidden = false;
    window.Dashboard2Charts.render(staleCanvas, {
      type: 'doughnut', labels: names,
      datasets: [{ label: 'Prazos de cartas', data: counts, color: '#7b20e8' }],
      options: { segmentColors: ['#ef4d4d', '#f5ad32', '#168df0', '#7827de'], cutout: '64%' },
    });
  }

  function renderOperationalFlow(data) {
    if (data.visual_demo === true) return;
    const region = document.getElementById('d2-flow-real');
    const fallback = document.querySelector('.dashboard2-flow .dashboard2-unavailable');
    const demoStages = document.getElementById('d2-flow-demo-stages');
    const moduleSelect = document.getElementById('d2-flow-module');
    const stagesNode = document.getElementById('d2-flow-real-stages');
    const progress = document.getElementById('d2-flow-real-progress');
    const legend = document.getElementById('d2-flow-real-legend');
    const note = document.getElementById('d2-flow-note');
    const metric = data.geral?.fluxo_operacional;
    if (!region || !moduleSelect || !stagesNode) return;
    region._dashboard2Data = data;
    region.hidden = true;
    if (demoStages) demoStages.hidden = true;
    if (fallback) fallback.hidden = false;
    if (progress) { progress.replaceChildren(); progress.hidden = true; progress.setAttribute('aria-label', 'Distribuição atual pelas etapas'); }
    if (legend) { legend.replaceChildren(); legend.hidden = true; }
    if (note) { note.replaceChildren(); note.hidden = true; }
    const flows = Array.isArray(metric?.fluxos) ? metric.fluxos.filter(flow => flow
      && typeof flow.chave === 'string' && flow.chave.trim()
      && typeof flow.titulo === 'string' && flow.titulo.trim()
      && Array.isArray(flow.etapas) && flow.etapas.length > 0
      && flow.etapas.every(stage => stage && typeof stage.key === 'string' && typeof stage.label === 'string'
        && (stage.count === null || safeCount(stage.count) !== null))) : [];
    // Backwards compatibility while older API instances finish deploying.
    if (flows.length === 0 && metric?.disponivel === true && metric.escopo === 'guias' && metric.etapas) {
      const oldStages = [
        ['cadastradas', 'Cadastradas'], ['aguardando_expedicao', 'Aguardando expedição'], ['expedidas', 'Expedidas'], ['enviadas', 'Enviadas'], ['cumpridas', 'Cumpridas'],
      ].map(([key, label]) => ({ key, label, count: safeCount(metric.etapas[key]) }));
      if (oldStages.some(stage => stage.count !== null)) flows.push({ chave: 'guias', titulo: 'Guias', etapas: oldStages, cobertura: metric.cobertura });
    }
    if (flows.length === 0) return;

    const oldChoice = moduleSelect.dataset.selectedFlow || moduleSelect.value;
    moduleSelect.replaceChildren();
    flows.forEach(flow => {
      const option = document.createElement('option');
      option.value = flow.chave;
      option.textContent = flow.titulo;
      moduleSelect.append(option);
    });
    const selected = flows.some(flow => flow.chave === oldChoice) ? oldChoice : flows[0].chave;
    moduleSelect.value = selected;
    moduleSelect.dataset.selectedFlow = selected;
    const moduleLabel = moduleSelect.closest?.('.dashboard2-flow-real-toolbar')?.querySelector('label');
    moduleSelect.hidden = flows.length < 2;
    if (moduleLabel) moduleLabel.hidden = flows.length < 2;
    if (moduleSelect.dataset.bound !== 'true') {
      moduleSelect.addEventListener('change', () => {
        moduleSelect.dataset.selectedFlow = moduleSelect.value;
        renderOperationalFlow(region._dashboard2Data);
      });
      moduleSelect.dataset.bound = 'true';
    }
    const flow = flows.find(item => item.chave === selected);
    if (!flow) return;
    stagesNode.setAttribute('aria-label', `Etapas atuais de ${flow.titulo}`);
    stagesNode.replaceChildren();
    if (progress) { progress.replaceChildren(); progress.hidden = true; }
    if (legend) { legend.replaceChildren(); legend.hidden = true; }
    const values = flow.etapas.map(stage => safeCount(stage.count));
    flow.etapas.forEach((stage, index) => {
      if (index > 0) {
        const arrow = document.createElement('b');
        arrow.setAttribute('aria-hidden', 'true');
        arrow.textContent = '›';
        stagesNode.append(arrow);
      }
      const item = document.createElement('span');
      item.className = 'dashboard2-flow-stage';
      const label = document.createElement('span');
      label.textContent = stage.label;
      const count = document.createElement('strong');
      count.textContent = values[index] === null ? unavailable : format(values[index]);
      if (values[index] === null) count.className = 'dashboard2-flow-count-unavailable';
      item.append(label, count);
      stagesNode.append(item);
    });

    const complete = flow.cobertura === 'completa' && values.every(value => value !== null);
    const knownValues = values.filter(value => value !== null);
    const knownTotal = knownValues.reduce((sum, value) => sum + value, 0);
    const flowNote = typeof flow.nota === 'string' ? flow.nota.trim() : '';
    const currentPosition = metric.escopo === 'posicao_atual';
    if (note) {
      const coverage = complete ? 'Cobertura completa.' : 'Cobertura parcial; etapas sem contagem confiável aparecem como indisponíveis.';
      const none = complete && knownTotal === 0 ? `Nenhuma etapa atual de ${flow.titulo.toLocaleLowerCase('pt-BR')}.` : '';
      note.textContent = [
        none,
        `${currentPosition ? 'Posição atual' : 'Dados do fluxo'} de ${flow.titulo}; não representa conversão histórica nem tempo na etapa.`,
        coverage,
        flowNote,
      ].filter(Boolean).join(' ');
      note.hidden = false;
    }
    if (progress && legend && complete && knownTotal > 0) {
      let knownIndex = 0;
      flow.etapas.forEach((stage, index) => {
        const count = values[index];
        const segment = document.createElement('span');
        segment.style.flexBasis = `${count / knownTotal * 100}%`;
        segment.style.backgroundColor = ['#8a36ec', '#f5b32c', '#3694ef', '#72d88d', '#21b747'][knownIndex % 5];
        segment.setAttribute('aria-hidden', 'true');
        progress.append(segment);
        const entry = document.createElement('span');
        entry.textContent = `${stage.label} ${format(Math.round(count / knownTotal * 100))}%`;
        legend.append(entry);
        knownIndex += 1;
      });
      progress.setAttribute('aria-label', `Distribuição atual completa de ${format(knownTotal)} itens entre as etapas de ${flow.titulo}.`);
      progress.hidden = false;
      legend.hidden = false;
    }
    region.hidden = false;
    if (fallback) fallback.hidden = true;
  }

  function coverageText(value) {
    if (typeof value !== 'string' || Number.isNaN(new Date(value).getTime())) return null;
    return new Intl.DateTimeFormat('pt-BR', {
      timeZone: 'America/Bahia', day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit',
    }).format(new Date(value));
  }

  function renderQueueEvolution(data) {
    if (data.visual_demo === true) return;
    const region = document.getElementById('d2-queue-real');
    const fallback = document.getElementById('d2-queue-unavailable');
    const canvas = document.getElementById('d2-queue-evolution-real-chart');
    const note = document.getElementById('d2-queue-note');
    const series = data.geral?.evolucao_fila;
    if (!region || !fallback || !canvas || !note) return;
    region.hidden = true;
    fallback.hidden = false;
    window.Dashboard2Charts?.destroyAll(region);
    document.getElementById('d2-queue-evolution-real-chart-data-table')?.remove?.();
    if (!series) return;
    const days = data.periodo_dias;
    const { labels, entradas, conclusoes, saldo } = series;
    const valid = series.escopo === 'tarefas_com_trilha' && series.interpretacao === 'variacao_acumulada_sem_estoque_inicial'
      && [7, 30, 90].includes(days) && Array.isArray(labels) && labels.length === days
      && labels.every(label => typeof label === 'string' && label.length > 0)
      && [entradas, conclusoes, saldo].every(values => Array.isArray(values) && values.length === days)
      && [...entradas, ...conclusoes].every(value => value === null || safeCount(value) !== null)
      && saldo.every(value => value === null || safeSignedCount(value) !== null)
      && (series.completa !== true || [...entradas, ...conclusoes, ...saldo].every(value => value !== null));
    if (!valid || !window.Dashboard2Charts) return;
    const hasValues = [...entradas, ...conclusoes, ...saldo].some(value => value !== null);
    if (!hasValues) return;
    const buckets = days === 7 ? 7 : days === 30 ? 6 : 9;
    const incoming = bucketSeries(labels, entradas, buckets, series.completa !== true);
    const completed = bucketSeries(labels, conclusoes, buckets, series.completa !== true);
    const net = bucketLastSeries(labels, saldo, buckets);
    if (!incoming || !completed || !net) return;
    const startedAt = coverageText(series.cobertura_inicio);
    canvas.hidden = false;
    canvas.setAttribute('aria-label', `Entradas e conclusões registradas para as tarefas instrumentadas no período selecionado. ${series.completa ? 'Cobertura completa desde o início do período.' : `Cobertura parcial${startedAt ? ` desde ${startedAt}` : '; início da cobertura indisponível'}.`} O saldo é a variação acumulada de entradas menos conclusões, não o tamanho absoluto da fila.`);
    fallback.hidden = true;
    region.hidden = false;
    note.hidden = false;
    note.textContent = `${series.completa ? 'Cobertura completa do período' : `Histórico parcial${startedAt ? ` desde ${startedAt}` : '; início indisponível'}`}. Saldo acumulado = entradas menos conclusões; não representa o tamanho absoluto da fila.${series.completa ? '' : ' Faixas sem cobertura aparecem vazias.'}`;
    window.Dashboard2Charts.render(canvas, {
      type: 'barline', labels: incoming.labels,
      datasets: [
        { type: 'bar', label: series.completa ? 'Entradas' : 'Entradas — mínimo identificado', data: incoming.values, color: '#8a36ec' },
        { type: 'bar', label: series.completa ? 'Conclusões' : 'Conclusões — mínimo identificado', data: completed.values, color: '#38bd63' },
        { type: 'line', label: 'Saldo acumulado de movimentos', data: net.values, color: '#30106a', stepped: true, pointRadius: 2 },
      ],
      options: { groupedBars: true, barPercentage: .68, categoryPercentage: .72, maxTicks: 6 },
    });
  }

  function renderUnitVision(data) {
    if (data.visual_demo === true) return;
    const region = document.getElementById('d2-unit-vision-real');
    const fallback = document.getElementById('d2-unit-vision-unavailable');
    const canvas = document.getElementById('d2-unit-vision-real-chart');
    const note = document.getElementById('d2-unit-vision-note');
    const series = data.geral?.visao_vara;
    if (!region || !fallback || !canvas || !note) return;
    region.hidden = true;
    fallback.hidden = false;
    window.Dashboard2Charts?.destroyAll(region);
    document.getElementById('d2-unit-vision-real-chart-data-table')?.remove?.();
    if (!series) return;
    const days = data.periodo_dias;
    const { labels, atividades, total } = series;
    const valid = series.escopo === 'etapas_concluidas_trilha' && [7, 30, 90].includes(days) && Array.isArray(labels) && labels.length === days
      && labels.every(label => typeof label === 'string' && label.length > 0)
      && Array.isArray(atividades) && atividades.length === days
      && atividades.every(value => value === null || safeCount(value) !== null)
      && safeCount(total) !== null
      && (series.completa === true
        ? atividades.every(value => value !== null) && atividades.reduce((sum, value) => sum + value, 0) === total
        : atividades.reduce((sum, value) => sum + (value ?? 0), 0) <= total);
    if (!valid || !window.Dashboard2Charts) return;
    const hasValues = atividades.some(value => value !== null);
    if (!hasValues) return;
    const startedAt = coverageText(series.cobertura_inicio);
    const partial = series.completa !== true;
    const periodTotal = `${partial ? '≥ ' : ''}${format(total)}`;
    setText('d2-unit-vision-total', periodTotal);
    const comparison = document.getElementById('d2-unit-vision-compare');
    const previous = safeCount(series.periodo_anterior_total);
    if (comparison) {
      comparison.removeAttribute('data-negative');
      comparison.removeAttribute('data-unavailable');
      if (!partial && previous !== null && previous > 0) {
        const delta = (total - previous) / previous * 100;
        const rounded = Math.round(Math.abs(delta) * 10) / 10;
        const prefix = delta > 0 ? '+' : delta < 0 ? '−' : '';
        comparison.textContent = `${delta > 0 ? '↑' : delta < 0 ? '↓' : '→'} ${prefix}${new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 1 }).format(rounded)}% vs período anterior`;
        if (delta < 0) comparison.dataset.negative = 'true';
      } else {
        comparison.textContent = 'Comparativo indisponível';
        comparison.dataset.unavailable = 'true';
      }
    }
    const previousLabel = document.getElementById('d2-unit-vision-previous-label');
    if (previousLabel) previousLabel.textContent = !partial && previous !== null ? `Anterior: ${format(previous)}` : 'Período anterior indisponível';
    const buckets = bucketSeries(labels, atividades, days === 7 ? 7 : days === 30 ? 6 : 9, partial);
    if (!buckets) return;
    canvas.hidden = false;
    canvas.setAttribute('aria-label', `${partial ? 'Pelo menos ' : ''}${format(total)} etapas concluídas registradas na trilha operacional da Vara nos últimos ${days} dias${partial ? `; histórico parcial${startedAt ? ` desde ${startedAt}` : ', início da cobertura indisponível'}` : ''}.`);
    fallback.hidden = true;
    region.hidden = false;
    note.hidden = false;
    note.textContent = partial ? `Mínimo de etapas concluídas registradas na trilha${startedAt ? ` desde ${startedAt}` : '; início da cobertura indisponível'}; dias sem cobertura não são estimados.` : 'Métrica limitada às etapas concluídas registradas na trilha operacional; cobertura desde a data informada.';
    window.Dashboard2Charts.render(canvas, {
      type: partial ? 'bar' : 'area', labels: buckets.labels,
      datasets: [{ label: partial ? 'Etapas concluídas — mínimo identificado' : 'Etapas concluídas registradas na trilha', data: buckets.values, color: '#7b20e8', fill: true, pointRadius: partial ? 2.5 : 0, spanGaps: false }],
      options: { hideAxes: true },
    });
  }

  function renderPendingAgeing(data) {
    if (data.visual_demo === true) return;
    const region = document.getElementById('d2-ageing-real');
    const fallback = document.getElementById('d2-ageing-unavailable');
    const list = document.getElementById('d2-ageing-list');
    const note = document.getElementById('d2-ageing-note');
    const series = data.geral?.envelhecimento_pendencias;
    if (!region || !fallback || !list || !note) return;
    region.hidden = true;
    fallback.hidden = false;
    list.replaceChildren();
    if (!series || !Array.isArray(series.faixas)) return;
    const tracked = safeCount(series.rastreadas);
    const total = safeCount(series.total_pendencias);
    const noDate = safeCount(series.sem_data);
    const complete = series.completa === true && tracked !== null && total !== null && tracked === total && noDate === 0;
    const ranges = series.faixas.slice(0, 4);
    if (ranges.length !== 4 || !ranges.every(item => item && typeof item.label === 'string' && item.label.trim())) return;
    const counts = ranges.map(item => safeCount(item.count));
    if (!counts.some(value => value !== null)) return;
    if (tracked !== null && counts.some(value => value !== null) && counts.reduce((sum, value) => sum + (value ?? 0), 0) > tracked) return;
    const maxKnown = Math.max(0, ...counts.filter(value => value !== null));
    const tones = ['green', 'blue', 'amber', 'red'];
    ranges.forEach((item, index) => {
      const count = counts[index];
      const row = document.createElement('div');
      row.className = 'dashboard2-ageing-row';
      const label = document.createElement('span');
      label.textContent = item.label;
      const track = document.createElement('span');
      track.className = 'dashboard2-ageing-track';
      const value = document.createElement('strong');
      if (count === null) {
        track.setAttribute('aria-hidden', 'true');
        value.textContent = unavailable;
      } else {
        const percent = complete && total > 0 ? Math.round(count / total * 100) : null;
        const fill = document.createElement('i');
        fill.className = `dashboard2-ageing-fill dashboard2-ageing-fill--${tones[index]}`;
        fill.style.width = `${maxKnown > 0 ? count / maxKnown * 100 : 0}%`;
        track.setAttribute('role', 'meter');
        track.setAttribute('aria-valuemin', '0');
        track.setAttribute('aria-valuemax', String(maxKnown > 0 ? maxKnown : 1));
        track.setAttribute('aria-valuenow', String(count));
        track.setAttribute('aria-label', `${item.label}: ${format(count)} pendências conhecidas${percent === null ? ', cobertura parcial' : `, ${percent}% do total`}`);
        track.append(fill);
        value.textContent = `${complete ? '' : '≥ '}${format(count)}${percent === null ? '' : ` (${percent}%)`}`;
      }
      row.append(label, track, value);
      list.append(row);
    });
    const fullCoverage = complete && counts.every(value => value !== null) && counts.reduce((sum, value) => sum + value, 0) === tracked;
    if (!fullCoverage) {
      const known = tracked === null ? 'quantidade rastreada indisponível' : `${format(tracked)} de ${total === null ? 'total indisponível' : format(total)} pendências com tempo conhecido`;
      note.textContent = `${known}${noDate === null ? '' : `; ${format(noDate)} sem data real de entrada`}.`;
      note.hidden = false;
    } else {
      note.hidden = true;
      note.textContent = '';
    }
    fallback.hidden = true;
    region.hidden = false;
  }

  function renderReadiness(readiness) {
    const region = document.getElementById('d2-readiness-real');
    const fallback = document.getElementById('d2-readiness-unavailable');
    const canvas = document.getElementById('d2-readiness-real-chart');
    if (!region || !fallback || !canvas) return;
    region.hidden = true;
    fallback.hidden = false;
    fallback.textContent = 'Dados de cumprimento indisponíveis.';
    window.Dashboard2Charts?.destroyAll(region);
    document.getElementById('d2-readiness-real-chart-data-table')?.remove?.();
    setText('d2-readiness-percent', null);
    setText('d2-readiness-count', null);
    canvas.setAttribute('aria-label', 'Dados de cumprimento indisponíveis.');
    const total = safeCount(readiness?.total_partes);
    const completed = safeCount(readiness?.partes_cumpridas);
    const remaining = safeCount(readiness?.partes_nao_concluidas);
    if (readiness?.disponivel !== true || readiness?.escopo !== 'partes_audiencias_futuras'
      || total === null || completed === null || remaining === null || completed + remaining !== total) return;
    if (total === 0) {
      if (readiness.percentual_cumprido !== null) return;
      fallback.textContent = 'Sem partes cadastradas nas audiências futuras.';
      return;
    }
    const percentage = readiness.percentual_cumprido;
    if (typeof percentage !== 'number' || !Number.isFinite(percentage)
      || percentage !== Math.round(completed / total * 1000) / 10) return;
    const displayPercentage = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 1 }).format(percentage);
    setText('d2-readiness-percent', `${displayPercentage}%`);
    setText('d2-readiness-count', `${format(completed)} de ${format(total)} partes`);
    canvas.setAttribute('aria-label', `${displayPercentage}%: ${format(completed)} de ${format(total)} partes com cumprimento concluído nas audiências futuras cadastradas.`);
    fallback.hidden = true;
    region.hidden = false;
    window.Dashboard2Charts?.render(canvas, { type: 'doughnut', labels: ['Cumprimento concluído', 'Não concluído'], datasets: [{ label: 'Partes', data: [completed, remaining], color: '#7b20e8' }], options: { segmentColors: ['#7b20e8', '#ded5eb'] } });
  }

  function renderReadiness(readiness) {
    const region = document.getElementById('d2-readiness-real');
    const fallback = document.getElementById('d2-readiness-unavailable');
    const canvas = document.getElementById('d2-readiness-real-chart');
    if (!region || !fallback || !canvas) return;
    region.hidden = true;
    fallback.hidden = false;
    fallback.textContent = 'Dados de cumprimento indisponíveis.';
    window.Dashboard2Charts?.destroyAll(region);
    document.getElementById('d2-readiness-real-chart-data-table')?.remove?.();
    setText('d2-readiness-percent', null);
    setText('d2-readiness-count', null);
    canvas.setAttribute('aria-label', 'Dados de cumprimento indisponíveis.');
    const total = safeCount(readiness?.total_partes);
    const completed = safeCount(readiness?.partes_cumpridas);
    const remaining = safeCount(readiness?.partes_nao_concluidas);
    if (readiness?.disponivel !== true || readiness?.escopo !== 'partes_audiencias_futuras'
      || total === null || completed === null || remaining === null || completed + remaining !== total) return;
    if (total === 0) {
      if (readiness.percentual_cumprido !== null) return;
      fallback.textContent = 'Sem partes cadastradas nas audiências futuras.';
      return;
    }
    const percentage = readiness.percentual_cumprido;
    if (typeof percentage !== 'number' || !Number.isFinite(percentage)
      || percentage !== Math.round(completed / total * 1000) / 10) return;
    const displayPercentage = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 1 }).format(percentage);
    setText('d2-readiness-percent', `${displayPercentage}%`);
    setText('d2-readiness-count', `${format(completed)} de ${format(total)} partes`);
    canvas.setAttribute('aria-label', `${displayPercentage}%: ${format(completed)} de ${format(total)} partes com cumprimento concluído nas audiências futuras cadastradas.`);
    fallback.hidden = true;
    region.hidden = false;
    window.Dashboard2Charts?.render(canvas, { type: 'doughnut', labels: ['Cumprimento concluído', 'Não concluído'], datasets: [{ label: 'Partes', data: [completed, remaining], color: '#7b20e8' }], options: { segmentColors: ['#7b20e8', '#ded5eb'] } });
  }

  function renderGuideExpeditionChart(data) {
    if (data.visual_demo === true) return;
    const canvas = document.getElementById('d2-unit-guides-chart');
    const series = data.geral?.guias_expedidas?.periodo;
    const periodDays = data.periodo_dias;
    const labels = series?.labels, values = series?.values;
    const identifiedPartial = series?.identified_partial === true && series?.complete === false && safeCount(series?.total) !== null && series.total > 0;
    const valid = [7, 30, 90].includes(periodDays) && Array.isArray(labels) && labels.length === periodDays
      && labels.every(label => typeof label === 'string' && label.length > 0)
      && Array.isArray(values) && values.length === periodDays
      && values.every(value => value === null || safeCount(value) !== null)
      && values.some(value => value !== null)
      && safeCount(series?.total) !== null
      && values.reduce((sum, value) => sum + (value ?? 0), 0) === series.total
      && (identifiedPartial || typeof series.coverage_started_at === 'string');
    if (!valid || !canvas || !window.Dashboard2Charts) return;
    const buckets = bucketSeries(labels, values, periodDays === 7 ? 7 : periodDays === 30 ? 6 : 9, identifiedPartial);
    if (!buckets) return;
    const start = typeof series.coverage_started_at === 'string' ? new Date(series.coverage_started_at) : null;
    if (start && Number.isNaN(start.getTime())) return;
    const startedAt = start ? new Intl.DateTimeFormat('pt-BR', {
      timeZone: 'America/Bahia', day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit',
    }).format(start) : null;
    setText('d2-unit-guides-value', `${identifiedPartial ? '≥ ' : ''}${format(series.total)}`);
    const delta = document.getElementById('d2-unit-guides-delta');
    if (delta) {
      delta.textContent = identifiedPartial ? 'Mínimo identificado · histórico incompleto' : series.complete === true ? 'Variação indisponível' : `Histórico desde ${startedAt}`;
      delta.dataset.unavailable = 'true';
    }
    canvas.hidden = false;
    canvas.setAttribute('aria-label', identifiedPartial
      ? `Últimos ${periodDays} dias: pelo menos ${format(series.total)} movimentações de expedição identificadas; histórico incompleto. Pontos sem registros comprovados aparecem sem cobertura.`
      : `Últimos ${periodDays} dias, com histórico de expedição desde ${startedAt}: ${format(series.total)} guias. Os pontos anteriores ao início da trilha aparecem sem cobertura, não como zero.`);
    window.Dashboard2Charts.render(canvas, { type: 'area', labels: buckets.labels, datasets: [
      { label: identifiedPartial ? 'Expedições — mínimo identificado' : 'Guias expedidas', data: buckets.values, color: '#7b20e8', fill: true, pointRadius: identifiedPartial ? 3 : 0, spanGaps: false },
    ], options: { hideAxes: true } });
  }

  async function load(periodDays = selectedPeriod) {
    const requestId = ++latestLoad;
    const error = document.getElementById('dashboard2-error');
    setLoading(true);
    try {
      const response = await fetch(`/api/dashboard/resumo-v2.php?dias=${periodDays}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
      const data = await response.json();
      if (requestId !== latestLoad) return;
      if (!response.ok) throw new Error(data.error || 'Não foi possível carregar os indicadores.');
      if (error) { error.hidden = true; error.textContent = ''; }

      renderUnitMetrics(data);
      renderDemoPanels(data);
      renderWorkMetrics(data);
      renderVolumeChart(data);
      renderOfficesChart(data);
      renderDailyUnitChart(data, { metric: 'editais_cadastrados', key: 'edicts', label: 'Editais cadastrados', type: 'line', color: '#ef4d4d', bucketCount: 7, datasetOptions: { tension: 0, pointRadius: 2 } });
      renderProtectionMonthlyChart(data);
      renderGuideExpeditionChart(data);
      renderDailyUnitChart(data, { metric: 'audiencias_cadastradas', key: 'hearings', label: 'Audiências cadastradas', type: 'line', color: '#168df0', datasetOptions: { stepped: true, pointRadius: 0 } });
      renderLetterDeadlineRadar(data);
      renderOperationalFlow(data);
      renderQueueEvolution(data);
      renderUnitVision(data);
      renderPendingAgeing(data);

      const offices = data.geral?.oficios_cadastrados?.ano;
      const cartorio = safeCount(offices?.cartorio);
      const gabinete = safeCount(offices?.gabinete);
      setText('d2-offices', cartorio === null || gabinete === null ? null : format(cartorio + gabinete));

      const totalQueues = safeCount(data.geral?.tarefas_abertas);
      setText('d2-queues', data.fila_parcial === false && totalQueues !== null ? format(totalQueues) : null);
      // The legacy contract covers D0..D+7 and uses CURDATE; the approved card needs D0..D+6 in America/Bahia.
      renderQueues(data);
      renderAlerts(data.alertas);
      renderPending(data.pendencias_cartorio);
      if (data.visual_demo !== true) { renderRealAgenda(data.agenda); renderReadiness(data.agenda?.prontidao); }
    } catch (cause) {
      if (requestId !== latestLoad) return;
      if (error) {
        error.textContent = cause?.message || 'Não foi possível carregar os indicadores.';
        error.hidden = false;
      }
      if (typeof window !== 'undefined') window.Dashboard2Charts?.destroyAll(document.getElementById('dashboard2'));
      renderReadiness(null);
      renderOperationalFlow({});
      renderQueueEvolution({});
      renderUnitVision({});
      renderPendingAgeing({});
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
      renderLetterDeadlineRadar({});
      renderPending(null);
    } finally { if (requestId === latestLoad) setLoading(false); }
  }

  setLoading(true);
  initExpandableCards();
  initDashboardControls();
  document.addEventListener('DOMContentLoaded', () => load());
})();
