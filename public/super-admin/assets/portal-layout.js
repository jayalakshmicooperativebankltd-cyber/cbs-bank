(() => {
  const toggle = document.querySelector('.portal-menu-toggle');
  const nav = document.getElementById('portal-navigation');
  if (!toggle || !nav) return;
  function setOpen(open) {
    nav.classList.toggle('is-open', open);
    toggle.setAttribute('aria-expanded', String(open));
  }
  toggle.addEventListener('click', () => setOpen(toggle.getAttribute('aria-expanded') !== 'true'));
  nav.addEventListener('click', event => {
    const button = event.target.closest('[data-nav]');
    if (button && matchMedia('(max-width: 820px)').matches) {
      setOpen(false);
      toggle.focus();
    }
  });
})();
