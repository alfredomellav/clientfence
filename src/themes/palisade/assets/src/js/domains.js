/**
 * The Domains page (mod_servicedomain_index.html.twig): its filter bar and page size are plain GET forms;
 * a select applies as soon as it changes, so the page size needs no Show button.
 */
export default function initDomains(root) {
  root.querySelectorAll('form[data-cf-autosubmit]').forEach((form) => {
    form.querySelectorAll('select').forEach((select) => select.addEventListener('change', () => form.requestSubmit()));
    form.querySelectorAll('[data-cf-no-js]').forEach((button) => { button.hidden = true; });
  });
}
