/**
 * @file
 * Shows the figures of a day, with the pointer or the arrow keys.
 */

((Drupal, once) => {
  const element = (className, text = '') => {
    const item = document.createElement('div');
    item.className = className;
    item.textContent = text;
    return item;
  };

  const initialize = (chart) => {
    const plot = chart.querySelector('.matomo-site-kit-chart__plot');
    const heads = [...chart.querySelectorAll('thead th')].slice(1);
    const days = [...chart.querySelectorAll('tbody tr')];
    let layer = null;
    let current = -1;

    const describe = (index) => {
      const values = [...days[index].querySelectorAll('td')].map(
        (cell, position) =>
          `${cell.textContent} ${heads[position].textContent}`,
      );
      const date = days[index].querySelector('th').textContent;
      plot.setAttribute('aria-valuenow', index + 1);
      plot.setAttribute('aria-valuetext', `${date}: ${values.join(', ')}`);
    };

    const hide = () => {
      if (layer) {
        layer.remove();
      }
      layer = null;
      current = -1;
    };

    const show = (index) => {
      if (index === current) {
        return;
      }
      hide();
      current = index;
      describe(index);
      const day = days[index];
      const x = Number(day.dataset.x);
      const tooltip = element('matomo-site-kit-chart__tooltip');
      const cursor = element('matomo-site-kit-chart__cursor');
      layer = document.createElement('div');
      cursor.style.left = `${x}%`;
      layer.append(cursor, tooltip);
      tooltip.append(element('', day.querySelector('th').textContent));

      day.querySelectorAll('td').forEach((cell, position) => {
        const { slot } = heads[position].dataset;
        const color = `matomo-site-kit-color-${slot}`;
        if (cell.dataset.y) {
          const point = element(`matomo-site-kit-chart__point ${color}`);
          point.style.left = `${x}%`;
          point.style.top = `${cell.dataset.y}%`;
          layer.append(point);
        }
        const row = element('');
        const key = document.createElement('span');
        const value = document.createElement('strong');
        key.className = `matomo-site-kit-key ${color}`;
        value.textContent = cell.textContent;
        row.append(key, value, ` ${heads[position].textContent}`);
        tooltip.append(row);
      });

      // The tooltip stays on the side where there is room.
      if (x > 50) {
        tooltip.style.right = `calc(${100 - x}% + 0.75rem)`;
      } else {
        tooltip.style.left = `calc(${x}% + 0.75rem)`;
      }
      plot.append(layer);
    };

    if (!days.length) {
      return;
    }
    plot.setAttribute('role', 'slider');
    plot.setAttribute('tabindex', '0');
    plot.setAttribute('aria-valuemin', 1);
    plot.setAttribute('aria-valuemax', days.length);
    describe(days.length - 1);

    plot.addEventListener('pointermove', (event) => {
      const { left, width } = plot.getBoundingClientRect();
      const x = (100 * (event.clientX - left)) / width;
      const distances = days.map((day) => Math.abs(Number(day.dataset.x) - x));
      show(distances.indexOf(Math.min(...distances)));
    });
    plot.addEventListener('pointerleave', hide);

    plot.addEventListener('focus', () => show(days.length - 1));
    plot.addEventListener('blur', hide);
    plot.addEventListener('keydown', (event) => {
      const last = days.length - 1;
      const previousDay = Math.max(0, current - 1);
      const nextDay = Math.min(last, current + 1);
      const next = {
        ArrowLeft: previousDay,
        ArrowDown: previousDay,
        ArrowRight: nextDay,
        ArrowUp: nextDay,
        Home: 0,
        End: last,
      }[event.key];
      if (event.key === 'Escape') {
        hide();
      } else if (next !== undefined) {
        event.preventDefault();
        show(next);
      }
    });
  };

  Drupal.behaviors.matomoSiteKitChart = {
    attach(context) {
      once(
        'matomo-site-kit-chart',
        '[data-matomo-site-kit-chart]',
        context,
      ).forEach(initialize);
    },
  };
})(Drupal, once);
