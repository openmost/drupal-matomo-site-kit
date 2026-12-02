/**
 * @file
 * Pushes an event to the dataLayer when a form is submitted.
 */

((document, drupalSettings) => {
  const { forms: dataLayer } = drupalSettings.matomoSiteKit || {};
  if (!dataLayer) {
    return;
  }

  document.addEventListener('submit', (event) => {
    const form = event.target;
    // GET forms are searches and filters. The default action is prevented on
    // forms that failed the validation or were already submitted.
    const method = form.getAttribute('method') || 'get';
    if (event.defaultPrevented || method.toLowerCase() !== 'post') {
      return;
    }

    // The machine name is stable, unlike the id attribute. Attributes are read
    // as such because a field called "id" or "method" hides the property.
    const machineName = form.querySelector('input[name="form_id"]');
    const { submitter } = event;
    window[dataLayer] = window[dataLayer] || [];
    window[dataLayer].push({
      event: 'form_submit',
      form_id: machineName ? machineName.value : form.getAttribute('id'),
      form_name: form.getAttribute('name') || form.getAttribute('aria-label'),
      form_submit_text: submitter
        ? (submitter.value || submitter.textContent).trim()
        : null,
    });
  });
})(document, drupalSettings);
