/**
 * @file
 * Shows the vertical tabs that apply to the selected tracking method.
 */

(($, Drupal, once) => {
  // Lists the options in use, except the ones of other tracking methods.
  const summarize = (pane) => {
    const names = [
      ...pane.querySelectorAll('[data-matomo-site-kit-summary]'),
    ].filter((field) => {
      const hidden = field.closest('[style*="display: none"]');
      const used = ['checkbox', 'radio'].includes(field.type)
        ? field.checked
        : Boolean(field.value && field.value.trim());
      return used && (!hidden || hidden.contains(pane));
    });
    const text = names.map((field) => field.dataset.matomoSiteKitSummary);
    return Drupal.checkPlain(
      [...new Set(text)].join(', ') ||
        pane.dataset.matomoSiteKitState ||
        (pane.querySelector('[data-matomo-site-kit-summary]')
          ? Drupal.t('None')
          : ''),
    );
  };

  Drupal.behaviors.matomoSiteKitSettings = {
    attach(context) {
      once(
        'matomo-site-kit-settings',
        '.matomo-site-kit-settings',
        context,
      ).forEach((form) => {
        const panes = [
          ...form.querySelectorAll('[data-matomo-site-kit-methods]'),
        ];

        form.querySelectorAll('.vertical-tabs__pane').forEach((pane) => {
          $(pane).drupalSetSummary(() => summarize(pane));
        });

        const host = form.querySelector('[name="host"]');
        host.addEventListener('change', () => {
          host.value = host.value.trim().replace(/\/+$/, '');
        });

        const update = () => {
          const { value } = form.querySelector('[name="method"]:checked');
          const active = form.querySelector('.vertical-tabs__pane[open]');

          panes.forEach((pane) => {
            const visible = pane.dataset.matomoSiteKitMethods
              .split(' ')
              .includes(value);
            const tab = $(pane).data('verticalTab');
            // Small screens have no tabs, only details.
            if (!tab) {
              pane.hidden = !visible;
            } else if (visible) {
              tab.tabShow();
            } else {
              tab.tabHide();
            }
          });

          // The fields of the method are shown after this event.
          setTimeout(() => $(form).find('details').trigger('summaryUpdated'));

          // Both functions above also change the active tab.
          const next =
            active && !active.classList.contains('vertical-tab--hidden')
              ? active
              : form.querySelector(
                  '.vertical-tabs__pane:not(.vertical-tab--hidden)',
                );
          if (next) {
            $(next).data('verticalTab').focus();
          }
        };

        form.querySelectorAll('[name="method"]').forEach((radio) => {
          radio.addEventListener('change', update);
        });
        update();
      });
    },
  };
})(jQuery, Drupal, once);
