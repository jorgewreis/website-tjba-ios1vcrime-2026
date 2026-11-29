(() => {
  'use strict';

  const COLORS = Object.freeze({
    purple: '#7b20e8',
    purpleLight: '#a56af2',
    green: '#24b65b',
    blue: '#168df0',
    orange: '#f6a623',
    red: '#ef4444',
    muted: '#77738d',
    grid: 'rgba(76, 54, 133, 0.13)',
  });
  const DONUT_COLORS = [COLORS.red, COLORS.orange, COLORS.blue, COLORS.purple];
  const TYPES = new Set(['bar', 'line', 'area', 'barline', 'splitbar', 'splitBar', 'progress', 'horizontalProgress', 'doughnut']);
  const MIXED_TYPES = new Set(['bar', 'line']);
  const activeCharts = new Set();
  const chartByCanvas = new WeakMap();

  function isCanvas(value) {
    return typeof HTMLCanvasElement !== 'undefined' && value instanceof HTMLCanvasElement;
  }

  function reducedMotion() {
    return typeof window.matchMedia === 'function'
      && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  }

  function getChart() {
    if (typeof window.Chart !== 'function') {
      throw new Error('Chart.js precisa ser carregado antes de Dashboard2Charts.');
    }
    return window.Chart;
  }

  function canonicalType(type) {
    if (type === 'splitBar') return 'splitbar';
    if (type === 'horizontalProgress') return 'progress';
    if (type === 'area') return 'area';
    if (type === 'barline') return 'barline';
    return type;
  }

  function segmentColors(spec) {
    const overrides = spec.options?.segmentColors || [];
    return spec.labels.map((_, index) => overrides[index] || DONUT_COLORS[index % DONUT_COLORS.length]);
  }

  function rgba(color, alpha) {
    const match = /^#([\da-f]{3}|[\da-f]{6})$/i.exec(color);
    if (!match) return color;
    const hex = match[1].length === 3 ? match[1].split('').map(char => char + char).join('') : match[1];
    return `rgba(${parseInt(hex.slice(0, 2), 16)}, ${parseInt(hex.slice(2, 4), 16)}, ${parseInt(hex.slice(4, 6), 16)}, ${alpha})`;
  }

  function chartTypeFor(type, dataset) {
    if (type === 'barline') return MIXED_TYPES.has(dataset.type) ? dataset.type : 'bar';
    return type === 'area' ? 'line' : type === 'progress' || type === 'splitbar' ? 'bar' : type;
  }

  function buildDataset(dataset, index, spec) {
    const type = canonicalType(spec.type);
    const chartType = chartTypeFor(type, dataset);
    const color = type === 'doughnut' ? DONUT_COLORS[index % DONUT_COLORS.length] : dataset.color;
    const line = chartType === 'line';
    const fill = type === 'area' || dataset.fill === true;
    const split = type === 'splitbar' || type === 'progress';

    return {
      label: dataset.label,
      data: dataset.data.slice(),
      type: chartType,
      borderColor: color,
      backgroundColor: type === 'doughnut'
        ? segmentColors(spec)
        : line && fill ? rgba(color, 0.17) : color,
      borderWidth: line ? 2.5 : 0,
      borderRadius: line ? 0 : split ? 0 : 5,
      borderSkipped: false,
      ...(!line && !split && type !== 'doughnut' ? {
        ...(Number.isFinite(spec.options?.barPercentage) ? { barPercentage: spec.options.barPercentage } : {}),
        ...(Number.isFinite(spec.options?.categoryPercentage) ? { categoryPercentage: spec.options.categoryPercentage } : {}),
        ...(Number.isFinite(spec.options?.maxBarThickness) ? { maxBarThickness: spec.options.maxBarThickness }
          : spec.options?.hideAxes ? { maxBarThickness: 7 } : {}),
      } : {}),
      pointRadius: line ? (Number.isFinite(dataset.pointRadius) ? dataset.pointRadius : 2.5) : 0,
      pointHoverRadius: line ? (Number.isFinite(dataset.pointHoverRadius) ? dataset.pointHoverRadius : 5) : 0,
      pointBackgroundColor: color,
      pointBorderColor: '#fff',
      pointBorderWidth: line ? 2 : 0,
      fill,
      tension: line ? (Number.isFinite(dataset.tension) ? dataset.tension : dataset.stepped === true ? 0 : 0.35) : 0,
      ...(line && dataset.stepped === true ? { stepped: true } : {}),
      spanGaps: dataset.spanGaps === true,
      ...(split ? { stack: 'dashboard2-progress' } : {}),
      ...(type === 'barline' ? { order: line ? 0 : 1 } : {}),
    };
  }

  function numberText(value, percent) {
    if (value === null || value === undefined || !Number.isFinite(Number(value))) return 'Indisponível';
    return `${new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 1 }).format(Number(value))}${percent ? '%' : ''}`;
  }

  function axisOptions(spec) {
    const type = canonicalType(spec.type);
    const options = spec.options || {};
    const verticalBars = type === 'progress' || type === 'splitbar';
    const hidden = options.hideAxes === true || verticalBars;
    if (type === 'doughnut') return {};
    const x = {
      display: !hidden,
      grid: { display: false },
      border: { display: false },
      ticks: {
        display: !hidden,
        color: COLORS.muted,
        maxTicksLimit: Number.isInteger(options.maxTicks) && options.maxTicks > 0 ? options.maxTicks : 7,
        maxRotation: 0,
        autoSkip: Array.isArray(options.visibleTickIndices) ? false : true,
        ...(Array.isArray(options.visibleTickIndices) ? {
          callback: (value, index) => options.visibleTickIndices.includes(index) ? spec.labels[index] : '',
        } : {}),
      },
      stacked: verticalBars || options.stacked === true,
    };
    const y = {
      display: !hidden,
      beginAtZero: options.yMin === undefined,
      grid: { color: COLORS.grid, drawTicks: false },
      border: { display: false },
      ticks: {
        display: !hidden,
        color: COLORS.muted,
        maxTicksLimit: Number.isInteger(options.maxTicks) && options.maxTicks > 0 ? options.maxTicks : 5,
        padding: 7,
        ...(options.percent === true ? { callback: value => `${value}%` } : {}),
      },
      stacked: verticalBars || options.stacked === true,
    };
    if (Number.isFinite(options.yMin)) y.min = options.yMin;
    if (Number.isFinite(options.yMax)) y.max = options.yMax;
    if (Number.isFinite(options.yStep) && options.yStep > 0) y.ticks.stepSize = options.yStep;
    return { x, y };
  }

  function cardTooltip({ chart, tooltip }) {
    let element = document.getElementById('dashboard2-chart-tooltip');
    if (!tooltip || tooltip.opacity === 0 || !tooltip.dataPoints?.length) {
      if (element) element.hidden = true;
      return;
    }
    if (!element) {
      element = document.createElement('div');
      element.id = 'dashboard2-chart-tooltip';
      element.className = 'dashboard2-chart-tooltip';
      element.setAttribute('role', 'tooltip');
      document.body.append(element);
    }
    element.replaceChildren();
    const title = document.createElement('strong');
    title.className = 'dashboard2-chart-tooltip-title';
    title.textContent = tooltip.dataPoints[0].label || '';
    element.append(title);
    tooltip.dataPoints.forEach(point => {
      const row = document.createElement('div');
      row.className = 'dashboard2-chart-tooltip-row';
      const swatch = document.createElement('span');
      swatch.className = 'dashboard2-chart-tooltip-swatch';
      const color = point.dataset?.borderColor;
      if (typeof color === 'string' && /^#[\da-f]{3}(?:[\da-f]{3})?$/i.test(color)) swatch.style.backgroundColor = color;
      const label = document.createElement('span');
      label.textContent = point.dataset?.label || 'Valor';
      const value = document.createElement('b');
      value.textContent = numberText(point.raw, false);
      row.append(swatch, label, value);
      element.append(row);
    });
    element.hidden = false;
    const rect = chart.canvas.getBoundingClientRect();
    const width = element.offsetWidth, height = element.offsetHeight;
    const x = rect.left + tooltip.caretX;
    const y = rect.top + tooltip.caretY;
    const left = Math.max(8, Math.min(window.innerWidth - width - 8, x - width / 2));
    const top = y - height - 12 >= 8 ? y - height - 12 : Math.min(window.innerHeight - height - 8, y + 12);
    element.style.left = `${Math.round(left)}px`;
    element.style.top = `${Math.max(8, Math.round(top))}px`;
  }

  function buildOptions(spec, isCardChart = false) {
    const type = canonicalType(spec.type);
    const options = spec.options || {};
    const percent = options.percent === true;
    const horizontal = type === 'progress' || type === 'splitbar';
    return {
      responsive: true,
      maintainAspectRatio: false,
      indexAxis: horizontal ? 'y' : 'x',
      animation: reducedMotion() ? false : { duration: 420, easing: 'easeOutQuart' },
      interaction: { mode: 'index', intersect: false },
      onHover(event, active) {
        const target = event?.native?.target;
        if (target?.style) target.style.cursor = active.length ? 'pointer' : 'default';
      },
      plugins: {
        legend: { display: false },
        tooltip: {
          enabled: !isCardChart,
          ...(isCardChart ? { external: cardTooltip } : {}),
          backgroundColor: 'rgba(30, 17, 66, 0.96)',
          titleColor: '#fff',
          bodyColor: '#fff',
          borderColor: 'rgba(255,255,255,.22)',
          borderWidth: 1,
          padding: 9,
          callbacks: {
            label(context) {
              const name = context.dataset?.label ? `${context.dataset.label}: ` : '';
              return `${name}${numberText(context.parsed?.x ?? context.parsed?.y ?? context.parsed, percent)}`;
            },
          },
        },
      },
      scales: axisOptions(spec),
      ...(type === 'doughnut' ? { cutout: '68%', radius: '96%', rotation: -90 } : {}),
      ...(horizontal ? { datasets: { bar: { barPercentage: 1, categoryPercentage: 1 } } } : {}),
    };
  }

  function validate(canvas, spec) {
    if (!isCanvas(canvas)) throw new TypeError('render espera um elemento canvas.');
    if (!spec || typeof spec !== 'object' || !TYPES.has(spec.type)) throw new TypeError('Tipo de gráfico inválido.');
    if (!Array.isArray(spec.labels) || !Array.isArray(spec.datasets)) throw new TypeError('labels e datasets devem ser arrays.');
    if (spec.options?.segmentColors !== undefined
      && (!Array.isArray(spec.options.segmentColors)
        || spec.options.segmentColors.some(color => typeof color !== 'string' || !/^#[\da-f]{3}(?:[\da-f]{3})?$/i.test(color)))) {
      throw new TypeError('segmentColors deve conter cores HEX #RGB ou #RRGGBB.');
    }
    spec.datasets.forEach(dataset => {
      if (!dataset || typeof dataset.label !== 'string' || !Array.isArray(dataset.data)
        || typeof dataset.color !== 'string' || !dataset.color.trim()) {
        throw new TypeError('Cada dataset precisa de label, data e color.');
      }
      if (dataset.data.some(value => value !== null && !Number.isFinite(Number(value)))) {
        throw new TypeError('Valores do dataset devem ser números ou null.');
      }
      if (dataset.stepped !== undefined && typeof dataset.stepped !== 'boolean') {
        throw new TypeError('stepped deve ser booleano.');
      }
      if (dataset.tension !== undefined && (!Number.isFinite(dataset.tension) || dataset.tension < 0 || dataset.tension > 1)) {
        throw new TypeError('tension deve ser um número entre 0 e 1.');
      }
      if (canonicalType(spec.type) === 'barline' && dataset.type !== undefined && !MIXED_TYPES.has(dataset.type)) {
        throw new TypeError('barline aceita dataset.type bar ou line.');
      }
    });
  }

  function render(canvas, spec) {
    validate(canvas, spec);
    const oldTooltip = document.getElementById('dashboard2-chart-tooltip');
    if (oldTooltip) oldTooltip.hidden = true;
    const Chart = getChart();
    const current = chartByCanvas.get(canvas) || Chart.getChart(canvas);
    if (current) {
      current.destroy();
      activeCharts.delete(current);
      chartByCanvas.delete(canvas);
    }
    const accessibleName = canvas.getAttribute('aria-label') || canvas.getAttribute('title') || canvas.dataset.title;
    if (!canvas.hasAttribute('role')) canvas.setAttribute('role', 'img');
    if (accessibleName && !canvas.hasAttribute('aria-label')) canvas.setAttribute('aria-label', accessibleName);
    const interactive = spec.options?.interactive !== false;
    canvas.tabIndex = interactive ? (canvas.tabIndex < 0 ? 0 : canvas.tabIndex) : -1;

    const chart = new Chart(canvas, {
      type: chartTypeFor(canonicalType(spec.type), {}),
      data: { labels: spec.labels.slice(), datasets: spec.datasets.map((dataset, index) => buildDataset(dataset, index, spec)) },
      options: buildOptions(spec, Boolean(canvas.closest('.dashboard2-kpi-chart'))),
    });
    const tableId = `${canvas.id || 'dashboard2-chart'}-data-table`;
    document.getElementById(tableId)?.remove();
    const table = document.createElement('table');
    table.id = tableId;
    table.className = 'dashboard2-sr-only';
    const caption = document.createElement('caption');
    caption.textContent = `${accessibleName || 'Dados do gráfico'}. Tabela acessível dos valores apresentados.`;
    table.append(caption);
    const head = document.createElement('thead');
    const headRow = document.createElement('tr');
    const labelHead = document.createElement('th');
    labelHead.scope = 'col';
    labelHead.textContent = 'Categoria';
    headRow.append(labelHead);
    spec.datasets.forEach(dataset => {
      const cell = document.createElement('th');
      cell.scope = 'col';
      cell.textContent = dataset.label;
      headRow.append(cell);
    });
    head.append(headRow);
    table.append(head);
    const body = document.createElement('tbody');
    spec.labels.forEach((label, rowIndex) => {
      const row = document.createElement('tr');
      const heading = document.createElement('th');
      heading.scope = 'row';
      heading.textContent = String(label);
      row.append(heading);
      spec.datasets.forEach(dataset => {
        const cell = document.createElement('td');
        cell.textContent = numberText(dataset.data[rowIndex], false);
        row.append(cell);
      });
      body.append(row);
    });
    table.append(body);
    canvas.parentElement?.append(table);
    const describedBy = new Set((canvas.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean));
    describedBy.add(tableId);
    canvas.setAttribute('aria-describedby', [...describedBy].join(' '));
    canvas.removeEventListener('keydown', canvas.__dashboard2KeyHandler);
    let activeIndex = -1;
    canvas.__dashboard2KeyHandler = event => {
      const total = chart.data.labels?.length || 0;
      if (event.key === 'Escape') {
        activeIndex = -1;
        chart.setActiveElements([]);
        chart.tooltip?.setActiveElements([], { x: 0, y: 0 });
        chart.update('none');
        return;
      }
      if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key) || total < 1) return;
      event.preventDefault();
      activeIndex = event.key === 'Home' ? 0 : event.key === 'End' ? total - 1 : (activeIndex + (event.key === 'ArrowRight' ? 1 : -1) + total) % total;
      const active = chart.data.datasets.map((_, datasetIndex) => ({ datasetIndex, index: activeIndex }));
      const point = chart.getDatasetMeta(0).data[activeIndex];
      const position = point ? { x: point.x, y: point.y } : { x: 0, y: 0 };
      chart.setActiveElements(active);
      chart.tooltip?.setActiveElements(active, position);
      chart.update('none');
    };
    if (interactive) canvas.addEventListener('keydown', canvas.__dashboard2KeyHandler);
    chartByCanvas.set(canvas, chart);
    activeCharts.add(chart);
    return chart;
  }

  function destroyAll(root) {
    const tooltip = document.getElementById('dashboard2-chart-tooltip');
    if (tooltip) tooltip.hidden = true;
    const Chart = window.Chart;
    const canvases = root
      ? new Set([...(isCanvas(root) ? [root] : []), ...(root.querySelectorAll ? root.querySelectorAll('canvas') : [])])
      : null;
    Array.from(activeCharts).forEach(chart => {
      if (!canvases || canvases.has(chart.canvas)) {
        chart.destroy();
        activeCharts.delete(chart);
        if (chart.canvas) chartByCanvas.delete(chart.canvas);
      }
    });
    if (canvases && typeof Chart?.getChart === 'function') {
      canvases.forEach(canvas => {
        const chart = Chart.getChart(canvas);
        if (chart) chart.destroy();
        chartByCanvas.delete(canvas);
      });
    }
  }

  window.Dashboard2Charts = Object.freeze({ render, destroyAll });
})();
