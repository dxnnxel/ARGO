/* settings.js - Settings dropdown, per-account dark mode and language. Load on every page: <script src="settings.js"></script> */
(function () {
  /* dropdown */
  document.querySelectorAll('.sub-toggle').forEach(function (t) {
    t.addEventListener('click', function (e) {
      e.preventDefault();
      var open = t.closest('.has-sub').classList.toggle('open');
      t.setAttribute('aria-expanded', open);
    });
  });

  /* dark mode: applied instantly, then saved to the user's account (set_theme.php) */
  var themeBtn = document.getElementById('themeToggle');
  if (themeBtn) themeBtn.addEventListener('click', function (e) {
    e.preventDefault();
    var dark = document.documentElement.classList.toggle('dark');
    try { localStorage.setItem('argo_theme', dark ? 'dark' : 'light'); } catch (err) {}
    fetch('set_theme.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: 'theme=' + (dark ? 'dark' : 'light'),
      credentials: 'same-origin'
    });
  });

  /* language: translates anything marked with data-i18n (saved in this browser) */
  var TEXT = {
    en:  { my_subject: 'My Subject', final_grades: 'Final Grades', archive: 'Archive', settings: 'Settings',
           change_profile: 'Change profile', dark_mode: 'Dark mode', logout: 'Log out' },
    fil: { my_subject: 'Aking Asignatura', final_grades: 'Pinal na Marka', archive: 'Arkibo', settings: 'Mga Setting',
           change_profile: 'Baguhin ang Profile', dark_mode: 'Madilim na Mode', logout: 'Mag-log out' }
  };
  function setLang(l) {
    document.querySelectorAll('[data-i18n]').forEach(function (el) {
      var v = (TEXT[l] || TEXT.en)[el.dataset.i18n];
      if (v) el.textContent = v;
    });
    document.documentElement.lang = l;
  }
  var sel = document.getElementById('langSelect'), saved = 'en';
  try { saved = localStorage.getItem('argo_lang') || 'en'; } catch (err) {}
  if (sel) {
    sel.value = saved;
    sel.addEventListener('change', function () {
      try { localStorage.setItem('argo_lang', sel.value); } catch (err) {}
      setLang(sel.value);
    });
  }
  setLang(saved);
})();
