<?php /* Settings dropdown for any sidebar: put <?php include 'settings_menu.php'; ?> inside <ul class="menu">.
         Needs the dropdown + dark-theme CSS in argo.css and <script src="settings.js"></script> on the page. */ ?>
<li class="has-sub">
  <a href="#" class="sub-toggle" aria-expanded="false">
    <i class="fas fa-cog"></i>
    <span data-i18n="settings">Settings</span>
    <i class="fas fa-chevron-down caret"></i>
  </a>
  <ul class="submenu">
    <li>
      <a href="profile.php"><i class="fas fa-user-edit"></i><span data-i18n="change_profile">Change profile</span></a>
    </li>
    <li class="lang-row">
      <i class="fas fa-language"></i>
      <select id="langSelect" aria-label="Language">
        <option value="en">English</option>
        <option value="fil">Filipino</option>
      </select>
    </li>
    <li>
      <a href="#" id="themeToggle">
        <i class="fas fa-moon"></i><span data-i18n="dark_mode">Dark mode</span>
        <span class="switch"><i></i></span>
      </a>
    </li>
  </ul>
</li>
