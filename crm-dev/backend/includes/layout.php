<?php
// includes/layout.php - Shared header/nav
function renderHeader(string $pageTitle = '', string $activePage = '', string $topbarRight = ''): void
{
  $user = currentUser();
  $flash = getFlash();
  ?>
  <!DOCTYPE html>
  <html lang="en">

  <head>
    <meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
    <script>
      // Frame-buster: if this page is ever loaded inside a frame, break out immediately
      if (window.top !== window.self) { window.top.location = window.self.location; }
    </script>
    <title><?= $pageTitle ? $pageTitle . ' — ' : '' ?><?= CRM_TITLE ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link
      href="https://fonts.googleapis.com/css2?family=Poppins:ital,wght@0,300;0,400;0,500;0,600;0,700;1,300;1,400;1,500&display=swap"
      rel="stylesheet">
    <style>
      *,
      *::before,
      *::after {
        box-sizing: border-box;
        margin: 0;
        padding: 0;
      }

      :root {
        --teal: #0d9488;
        --teal-dark: #0f766e;
        --teal-light: #f0fdfa;
        --teal-mid: #99f6e4;
        --navy: #0f172a;
        --slate: #334155;
        --muted: #64748b;
        --muted-light: #94a3b8;
        --border: #e2e8f0;
        --border-dark: #cbd5e1;
        --bg: #f8fafc;
        --white: #ffffff;
        --success: #10b981;
        --warning: #f59e0b;
        --danger: #ef4444;
        --info: #3b82f6;
        --sidebar-w: 240px;
        --sidebar-collapsed-w: 64px;

        /* ── Breakpoints (reference for @media rules) ─────────────────────
         *   xs   480px   tiny phones
         *   sm   640px   phones / small landscape
         *   md   768px   large phones / portrait tablet
         *   lg  1024px   landscape tablet / small laptop
         *   xl  1280px   laptop / desktop
         * ─────────────────────────────────────────────────────────────── */
      }

      body {
        font-family: 'Poppins', sans-serif;
        background: var(--bg);
        color: var(--navy);
        min-height: 100vh;
        display: flex;
        font-size: 14px;
        line-height: 1.5;
      }

      /* SIDEBAR */
      .sidebar {
        width: var(--sidebar-w);
        background: var(--navy);
        height: 100vh;
        position: fixed;
        left: 0;
        top: 0;
        display: flex;
        flex-direction: column;
        z-index: 100;
        overflow-y: auto;
        overflow-x: hidden;
        transition: width 0.25s ease, transform 0.28s cubic-bezier(0.4, 0, 0.2, 1);
      }

      .sidebar-brand {
        height: 68px;
        min-height: 68px;
        padding: 0 14px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        display: flex;
        align-items: center;
        gap: 10px;
        flex-shrink: 0;
      }

      .brand-icon {
        width: 36px;
        height: 36px;
        background: linear-gradient(135deg, var(--teal), var(--teal-dark));
        border-radius: 10px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 18px;
        flex-shrink: 0;
      }

      .brand-text {
        flex: 1;
        min-width: 0;
        overflow: hidden;
        max-width: 180px;
        opacity: 1;
        transition: max-width 0.25s ease, opacity 0.15s ease;
      }

      .brand-name {
        font-size: 15px;
        font-weight: 600;
        color: white;
        white-space: nowrap;
        line-height: 1.3;
      }

      .brand-sub {
        font-size: 11px;
        color: rgba(255, 255, 255, 0.4);
        white-space: nowrap;
      }

      .sidebar-collapse-btn {
        display: flex;
        align-items: center;
        justify-content: center;
        width: 26px;
        height: 26px;
        flex-shrink: 0;
        background: rgba(255, 255, 255, 0.07);
        border: none;
        border-radius: 7px;
        cursor: pointer;
        color: rgba(255, 255, 255, 0.45);
        font-size: 12px;
        line-height: 1;
        transition: background 0.15s, color 0.15s, transform 0.25s ease;
      }

      .sidebar-collapse-btn:hover {
        background: rgba(255, 255, 255, 0.15);
        color: white;
      }

      .sidebar-nav {
        padding: 10px 10px 6px;
        flex: 1;
        display: flex;
        flex-direction: column;
      }

      .nav-sep {
        height: 1px;
        background: rgba(255, 255, 255, 0.07);
        margin: 6px 4px 8px;
        flex-shrink: 0;
      }

      .nav-item {
        display: flex;
        align-items: center;
        gap: 10px;
        padding: 0 12px;
        height: 42px;
        border-radius: 9px;
        color: rgba(255, 255, 255, 0.6);
        text-decoration: none;
        font-size: 13.5px;
        font-weight: 400;
        transition: background 0.15s, color 0.15s, padding 0.25s ease;
        margin-bottom: 3px;
        overflow: hidden;
        white-space: nowrap;
        flex-shrink: 0;
      }

      .nav-item:hover {
        background: rgba(255, 255, 255, 0.07);
        color: white;
      }

      .nav-item.active {
        background: rgba(13, 148, 136, 0.25);
        color: #5eead4;
        font-weight: 500;
      }

      .nav-item .icon {
        font-size: 17px;
        width: 22px;
        height: 22px;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
      }

      .nav-label {
        overflow: hidden;
        max-width: 160px;
        opacity: 1;
        transition: max-width 0.25s ease, opacity 0.15s ease;
        white-space: nowrap;
      }

      .nav-item .badge-count {
        margin-left: auto;
        flex-shrink: 0;
        background: var(--teal);
        color: white;
        font-size: 11px;
        font-weight: 600;
        padding: 1px 6px;
        border-radius: 20px;
      }

      .nav-group {
        font-size: 10px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.1em;
        color: rgba(255, 255, 255, 0.25);
        padding: 14px 12px 4px;
        flex-shrink: 0;
        white-space: nowrap;
        overflow: hidden;
        transition: max-height 0.25s ease, opacity 0.15s ease, padding 0.25s ease;
        max-height: 40px;
      }

      body.sidebar-collapsed .nav-group {
        max-height: 0;
        opacity: 0;
        padding-top: 0;
        padding-bottom: 0;
      }

      .sidebar-footer {
        padding: 10px 10px 14px;
        border-top: 1px solid rgba(255, 255, 255, 0.08);
        flex-shrink: 0;
      }

      .account-menu {
        position: relative;
      }

      .user-info {
        display: flex;
        align-items: center;
        gap: 10px;
        padding: 9px 10px;
        height: 50px;
        border-radius: 9px;
        background: rgba(255, 255, 255, 0.05);
        cursor: pointer;
        user-select: none;
        transition: background 0.15s;
        overflow: hidden;
      }

      .user-info:hover {
        background: rgba(255, 255, 255, 0.09);
      }

      .user-details {
        flex: 1;
        min-width: 0;
        overflow: hidden;
        max-width: 200px;
        opacity: 1;
        transition: max-width 0.25s ease, opacity 0.15s ease;
      }

      .account-chevron {
        font-size: 10px;
        color: rgba(255, 255, 255, 0.35);
        transition: transform 0.2s, opacity 0.2s;
        line-height: 1;
        flex-shrink: 0;
      }

      .account-menu.open .account-chevron {
        transform: rotate(180deg);
      }

      .account-dropdown {
        display: none;
        position: absolute;
        bottom: calc(100% + 6px);
        left: 0;
        right: 0;
        background: #1e293b;
        border: 1px solid rgba(255, 255, 255, 0.1);
        border-radius: 9px;
        overflow: hidden;
        box-shadow: 0 -4px 16px rgba(0, 0, 0, 0.3);
        z-index: 200;
        min-width: 140px;
      }

      .account-menu.open .account-dropdown {
        display: block;
      }

      .user-avatar {
        width: 34px;
        height: 34px;
        background: linear-gradient(135deg, var(--teal), #2dd4bf);
        border-radius: 9px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 14px;
        font-weight: 700;
        color: white;
        flex-shrink: 0;
      }

      .user-name {
        font-size: 13px;
        color: white;
        font-weight: 500;
        white-space: nowrap;
      }

      .user-role {
        font-size: 11px;
        color: rgba(255, 255, 255, 0.4);
        white-space: nowrap;
      }

      .btn-logout {
        display: flex;
        align-items: center;
        gap: 8px;
        width: 100%;
        padding: 10px 14px;
        background: none;
        border: none;
        cursor: pointer;
        color: rgba(255, 255, 255, 0.55);
        font-size: 13px;
        font-family: 'Poppins', sans-serif;
        transition: all 0.15s;
        text-decoration: none;
        box-sizing: border-box;
      }

      .btn-logout:hover {
        background: rgba(239, 68, 68, 0.12);
        color: #fca5a5;
      }

      /* COLLAPSED SIDEBAR */
      body.sidebar-collapsed .sidebar {
        width: var(--sidebar-collapsed-w);
      }

      body.sidebar-collapsed .main {
        margin-left: var(--sidebar-collapsed-w);
      }

      body.sidebar-collapsed .brand-text {
        max-width: 0;
        opacity: 0;
      }

      body.sidebar-collapsed .brand-icon {
        display: none;
      }

      body.sidebar-collapsed .sidebar-brand {
        justify-content: center;
        padding: 0;
        gap: 0;
      }

      body.sidebar-collapsed .sidebar-collapse-btn {
        transform: rotate(180deg);
      }

      body.sidebar-collapsed .nav-item {
        justify-content: center;
        padding-left: 0;
        padding-right: 0;
      }

      body.sidebar-collapsed .nav-label {
        max-width: 0;
        opacity: 0;
      }

      body.sidebar-collapsed .user-info {
        justify-content: center;
      }

      body.sidebar-collapsed .user-details {
        max-width: 0;
        opacity: 0;
      }

      body.sidebar-collapsed .account-chevron {
        opacity: 0;
      }

      body.sidebar-collapsed .account-dropdown {
        left: calc(100% + 6px);
        right: auto;
        bottom: 0;
        min-width: 150px;
      }

      /* MAIN CONTENT */
      .main {
        margin-left: var(--sidebar-w);
        flex: 1;
        display: flex;
        flex-direction: column;
        min-height: 100vh;
        transition: margin-left 0.25s ease;
      }

      .topbar {
        padding: 0 28px;
        height: 60px;
        display: flex;
        align-items: center;
        justify-content: space-between;
      }

      .page-title {
        font-family: 'Poppins', sans-serif;
        font-size: 20px;
        font-weight: 600;
        color: var(--navy);
      }

      .topbar-right {
        display: flex;
        align-items: center;
        gap: 12px;
      }

      .content {
        padding: 0 28px 28px;
        flex: 1;
      }

      /* FLASH MESSAGES */
      .flash {
        padding: 12px 16px;
        border-radius: 10px;
        margin-bottom: 20px;
        font-size: 14px;
        font-weight: 500;
        display: flex;
        align-items: center;
        gap: 8px;
        opacity: 1;
        transition: opacity 0.5s ease, margin 0.5s ease, padding 0.5s ease, max-height 0.5s ease;
        max-height: 80px;
        overflow: hidden;
      }

      .flash.success {
        background: #f0fdf4;
        border: 1px solid #bbf7d0;
        color: #15803d;
      }

      .flash.error {
        background: #fef2f2;
        border: 1px solid #fecaca;
        color: #dc2626;
      }

      .flash.info {
        background: #eff6ff;
        border: 1px solid #bfdbfe;
        color: #1d4ed8;
      }

      /* CARDS */
      .card {
        background: white;
        border-radius: 14px;
        border: 1px solid var(--border);
        padding: 22px 24px;
        box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
      }

      .card-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 18px;
        padding-bottom: 14px;
        border-bottom: 1px solid var(--border);
      }

      .card-title {
        font-family: 'Poppins', sans-serif;
        font-size: 17px;
        font-weight: 600;
        color: var(--navy);
      }

      /* STATS GRID */
      .stats-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
        gap: 16px;
        margin-bottom: 24px;
      }

      .stat-card {
        background: white;
        border: 1px solid var(--border);
        border-radius: 14px;
        padding: 20px 22px;
        box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
        position: relative;
        overflow: hidden;
      }

      .stat-card::before {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        right: 0;
        height: 3px;
      }

      .stat-card.teal::before {
        background: linear-gradient(90deg, var(--teal), #2dd4bf);
      }

      .stat-card.blue::before {
        background: linear-gradient(90deg, #3b82f6, #60a5fa);
      }

      .stat-card.green::before {
        background: linear-gradient(90deg, #10b981, #34d399);
      }

      .stat-card.orange::before {
        background: linear-gradient(90deg, #f59e0b, #fbbf24);
      }

      .stat-card.purple::before {
        background: linear-gradient(90deg, #8b5cf6, #a78bfa);
      }

      .stat-label {
        font-size: 12px;
        font-weight: 500;
        color: var(--muted);
        text-transform: uppercase;
        letter-spacing: 0.05em;
        margin-bottom: 8px;
      }

      .stat-value {
        font-size: 28px;
        font-weight: 700;
        color: var(--navy);
        line-height: 1;
        font-family: 'Poppins', sans-serif;
      }

      .stat-sub {
        font-size: 12px;
        color: var(--muted);
        margin-top: 4px;
      }

      /* TABLES */
      .table-wrap {
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
        position: relative;
      }

      /* Thin styled scrollbar */
      .table-wrap::-webkit-scrollbar {
        height: 5px;
      }

      .table-wrap::-webkit-scrollbar-track {
        background: var(--bg);
        border-radius: 99px;
      }

      .table-wrap::-webkit-scrollbar-thumb {
        background: var(--border-dark);
        border-radius: 99px;
      }

      .table-wrap::-webkit-scrollbar-thumb:hover {
        background: var(--muted-light);
      }

      /* Right-edge fade hint when table overflows */
      @media (max-width: 768px) {
        .table-wrap {
          background:
            linear-gradient(to right, white 30%, transparent) left / 24px 100% no-repeat,
            linear-gradient(to left,  rgba(0,0,0,0.06) 0%, transparent 80%) right / 32px 100% no-repeat,
            white;
          background-attachment: local, scroll, local;
        }
      }

      table {
        width: 100%;
        border-collapse: collapse;
      }

      th {
        font-size: 12px;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        color: var(--muted);
        padding: 10px 14px;
        background: var(--bg);
        border-bottom: 1px solid var(--border);
        text-align: left;
        white-space: nowrap;
      }

      td {
        padding: 12px 14px;
        border-bottom: 1px solid var(--border);
        color: var(--slate);
        font-size: 14px;
        vertical-align: middle;
      }

      tr:last-child td {
        border-bottom: none;
      }

      tbody tr:hover {
        background: var(--bg);
      }

      .badge {
        display: inline-block;
        padding: 3px 9px;
        border-radius: 20px;
        font-size: 12px;
        font-weight: 600;
        white-space: nowrap;
      }

      /* FORMS */
      .form-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
        gap: 18px;
      }

      .form-group {
        display: flex;
        flex-direction: column;
        gap: 6px;
      }

      .form-group.full {
        grid-column: 1 / -1;
      }

      label {
        font-size: 13px;
        font-weight: 500;
        color: var(--slate);
      }

      input[type="text"],
      input[type="email"],
      input[type="tel"],
      input[type="date"],
      input[type="number"],
      input[type="time"],
      input[type="password"],
      select,
      textarea {
        padding: 0 13px;
        height: 42px;
        border: 2px solid var(--border);
        border-radius: 9px;
        font-size: 14px;
        font-family: 'Poppins', sans-serif;
        color: var(--navy);
        background: #f8fafc;
        transition: border-color 0.2s, box-shadow 0.2s;
        outline: none;
        width: 100%;
        box-sizing: border-box;
      }

      input:focus,
      select:focus,
      textarea:focus {
        border-color: var(--teal);
        box-shadow: 0 0 0 3px rgba(13, 148, 136, 0.1);
      }

      textarea {
        resize: vertical;
        min-height: 90px;
        height: auto;
        padding: 10px 13px;
      }

      .section-title {
        font-size: 12px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.08em;
        color: var(--teal);
        margin: 22px 0 12px;
        padding-bottom: 8px;
        border-bottom: 1px solid var(--teal-light);
      }

      .btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 7px;
        padding: 0 18px;
        height: 42px;
        border-radius: 9px;
        font-size: 14px;
        font-weight: 500;
        font-family: 'Poppins', sans-serif;
        cursor: pointer;
        border: none;
        transition: all 0.15s;
        text-decoration: none;
        white-space: nowrap;
        box-sizing: border-box;
      }

      .btn-primary {
        background: var(--teal);
        color: white;
      }

      .btn-primary:hover {
        background: var(--teal-dark);
      }

      .btn-secondary {
        background: var(--bg);
        color: var(--slate);
        border: 2px solid var(--border);
      }

      .btn-secondary:hover {
        background: var(--border);
        border-color: var(--border-dark);
      }

      .btn-danger {
        background: #fef2f2;
        color: #dc2626;
        border: 1px solid #fecaca;
      }

      .btn-danger:hover {
        background: #fee2e2;
      }

      .btn-sm {
        padding: 0 12px;
        height: 42px;
        font-size: 13px;
      }

      /* EMPTY STATE */
      .empty-state {
        text-align: center;
        padding: 56px 24px;
        color: var(--muted);
      }

      .empty-state .icon {
        font-size: 40px;
        margin-bottom: 12px;
      }

      .empty-state h3 {
        font-size: 16px;
        color: var(--slate);
        margin-bottom: 6px;
      }

      .empty-state p {
        font-size: 13px;
      }

      /* PAGINATION */
      .pagination {
        display: flex;
        align-items: center;
        gap: 6px;
        padding: 16px 0 0;
        justify-content: center;
      }

      .page-link {
        padding: 6px 12px;
        border: 1px solid var(--border);
        border-radius: 7px;
        font-size: 13px;
        color: var(--slate);
        text-decoration: none;
        transition: all 0.15s;
      }

      .page-link:hover,
      .page-link.active {
        background: var(--teal);
        color: white;
        border-color: var(--teal);
      }

      /* SEARCH BAR */
      .search-bar {
        display: flex;
        gap: 10px;
        align-items: center;
        margin-bottom: 18px;
      }

      .search-bar input {
        flex: 1;
        max-width: 320px;
      }

      /* FILTER ROW — wrapping flex bar for filters/search controls */
      .filter-row {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        align-items: stretch;
        margin-bottom: 18px;
      }

      .filter-input,
      .filter-select {
        height: 42px;
        padding: 0 13px;
        font-size: 13px;
        border: 2px solid var(--border);
        border-radius: 9px;
        font-family: 'Poppins', sans-serif;
        outline: none;
        color: var(--navy);
        background: #f8fafc;
        transition: border-color 0.2s, box-shadow 0.2s;
        box-sizing: border-box;
      }

      .filter-input { flex: 1; min-width: 160px; }
      .filter-select { cursor: pointer; }

      .filter-input:focus,
      .filter-select:focus {
        border-color: var(--teal);
        box-shadow: 0 0 0 3px rgba(13, 148, 136, 0.1);
      }

      .view-tabs {
        display: flex;
        background: var(--bg);
        border: 2px solid var(--border);
        border-radius: 9px;
        overflow: hidden;
        height: 42px;
        flex-shrink: 0;
      }

      .view-tab {
        display: flex;
        align-items: center;
        padding: 0 16px;
        font-size: 13px;
        font-weight: 500;
        font-family: 'Poppins', sans-serif;
        text-decoration: none;
        white-space: nowrap;
        height: 100%;
        color: var(--muted);
        border-right: 1px solid var(--border);
        transition: background 0.15s, color 0.15s;
      }

      .view-tab:last-child { border-right: none; }

      .view-tab.active {
        background: var(--teal);
        color: white;
      }

      .view-tab:hover:not(.active) {
        background: var(--teal-light);
        color: var(--teal-dark);
      }

      /* DATE RANGE — paired date inputs inline */
      .date-range {
        display: flex;
        align-items: center;
        gap: 6px;
        flex-shrink: 0;
      }

      .date-range .filter-input {
        flex: none;
        width: 140px;
        min-width: 110px;
      }

      .date-range-sep {
        font-size: 12px;
        color: var(--muted);
        font-weight: 500;
        white-space: nowrap;
        flex-shrink: 0;
      }

      /* DASHBOARD GRIDS */
      .dash-grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 20px;
      }

      /* TWO-COLUMN RESPONSIVE GRID */
      .two-col-grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 20px;
      }

      /* 2fr + 1fr RESPONSIVE LAYOUT (e.g. main content + narrow aside) */
      .two-col-main {
        display: grid;
        grid-template-columns: 2fr 1fr;
        gap: 20px;
      }

      /* 1fr + FIXED ASIDE (e.g. list + form panel at ~380px) */
      .main-aside {
        display: grid;
        grid-template-columns: 1fr 380px;
        gap: 20px;
        align-items: start;
      }

      /* HAMBURGER TOGGLE */
      .sidebar-toggle {
        display: none;
        align-items: center;
        justify-content: center;
        background: none;
        border: none;
        cursor: pointer;
        padding: 6px 8px;
        border-radius: 8px;
        color: var(--navy);
        font-size: 22px;
        line-height: 1;
        transition: background 0.15s;
        flex-shrink: 0;
      }

      .sidebar-toggle:hover {
        background: var(--bg);
      }

      /* SIDEBAR OVERLAY */
      .sidebar-overlay {
        display: none;
        position: fixed;
        inset: 0;
        background: rgba(0, 0, 0, 0.45);
        z-index: 99;
      }

      .sidebar-overlay.active {
        display: block;
      }

      /* ═══════════════════════════════════════════════════════════════════
         RESPONSIVE BREAKPOINTS
         xl  ≤ 1280px  laptop
         lg  ≤ 1024px  tablet landscape
         md  ≤  768px  tablet portrait / large phone
         sm  ≤  640px  phone
         xs  ≤  480px  small phone
         ═══════════════════════════════════════════════════════════════════ */

      /* ── xl: ≤ 1280px ──────────────────────────────────────────────────── */
      @media (max-width: 1280px) {
        .content {
          padding: 22px;
        }
      }

      /* ── lg: ≤ 1024px ──────────────────────────────────────────────────── */
      @media (max-width: 1024px) {
        .dash-grid,
        .two-col-grid,
        .two-col-main,
        .main-aside {
          grid-template-columns: 1fr !important;
        }

        .content {
          padding: 20px;
        }
      }

      /* ── md: ≤ 768px ───────────────────────────────────────────────────── */
      @media (max-width: 768px) {

        /* Hamburger: show in topbar */
        .sidebar-toggle { display: flex; }

        /* Desktop collapse button: hidden */
        .sidebar-collapse-btn { display: none; }

        /* Sidebar: slides in as full drawer */
        .sidebar {
          z-index: 200;
          transition: transform 0.28s cubic-bezier(0.4, 0, 0.2, 1), width 0.25s ease;
        }

        body.sidebar-collapsed .sidebar {
          transform: translateX(-100%);
          width: var(--sidebar-w) !important;
        }

        body:not(.sidebar-collapsed) .sidebar {
          transform: translateX(0);
          width: var(--sidebar-w) !important;
        }

        /* Reset desktop icon-strip overrides */
        body.sidebar-collapsed .brand-text   { max-width: 180px; opacity: 1; }
        body.sidebar-collapsed .brand-icon   { display: flex; }
        body.sidebar-collapsed .sidebar-brand { justify-content: flex-start; padding: 0 14px; gap: 10px; }
        body.sidebar-collapsed .nav-item     { justify-content: flex-start; padding-left: 12px; padding-right: 12px; }
        body.sidebar-collapsed .nav-label    { max-width: 160px; opacity: 1; }
        body.sidebar-collapsed .nav-group    { max-height: 40px; opacity: 1; padding-top: 14px; padding-bottom: 4px; }
        body.sidebar-collapsed .user-info    { justify-content: flex-start; }
        body.sidebar-collapsed .user-details { max-width: 200px; opacity: 1; }
        body.sidebar-collapsed .account-chevron  { opacity: 1; }
        body.sidebar-collapsed .account-dropdown { left: 0; right: 0; bottom: calc(100% + 6px); min-width: 140px; }

        /* Main: no sidebar margin */
        .main,
        body.sidebar-collapsed .main { margin-left: 0 !important; }

        /* Overlay when sidebar open */
        body:not(.sidebar-collapsed) .sidebar-overlay { display: block; }

        /* Topbar */
        .topbar { padding: 0 12px; gap: 8px; }

        .page-title {
          font-size: 16px;
          flex: 1;
          min-width: 0;
          overflow: hidden;
          text-overflow: ellipsis;
          white-space: nowrap;
        }

        .topbar-right {
          flex-shrink: 0;
          display: flex;
          align-items: center;
          gap: 8px;
        }

        /* Layout */
        .content { padding: 16px; }

        .stats-grid {
          grid-template-columns: repeat(2, 1fr) !important;
          gap: 10px;
        }

        .card { padding: 14px 16px; border-radius: 12px; }

        .card-header {
          flex-wrap: wrap;
          gap: 10px;
          margin-bottom: 14px;
        }

        .card-title  { font-size: 15px; }
        .stat-card   { padding: 14px 16px; }
        .stat-value  { font-size: 22px; }
        .stat-label  { font-size: 11px; }

        /* Forms */
        .form-grid {
          grid-template-columns: 1fr !important;
          gap: 14px;
        }

        /* Search / filter bars */
        .search-bar { flex-wrap: wrap; }
        .search-bar input { max-width: 100%; width: 100%; }

        /* Tables */
        table th,
        table td { padding: 8px 10px; font-size: 13px; }

        /* Buttons */
        .btn    { padding: 8px 14px; font-size: 13px; }
        .btn-sm { padding: 6px 11px; font-size: 12px; }

        /* Pagination */
        .pagination { flex-wrap: wrap; gap: 4px; }

        /* Filter row: keep wrapping, inputs flex 100% */
        .filter-row {
          gap: 8px;
        }
      }

      /* ── sm: ≤ 640px ───────────────────────────────────────────────────── */
      @media (max-width: 640px) {

        /* Filter row: stack vertically */
        .filter-row {
          flex-direction: column;
        }

        .filter-row .filter-input,
        .filter-row .filter-select,
        .filter-row input[type="text"],
        .filter-row input[type="date"],
        .filter-row select,
        .filter-row button,
        .filter-row a.btn {
          width: 100% !important;
          max-width: 100% !important;
          min-width: 0 !important;
          flex: 1 1 auto;
        }

        /* View tabs: full-width, equal tabs */
        .view-tabs { width: 100%; }

        .view-tab {
          flex: 1;
          justify-content: center;
          padding: 0 8px;
          font-size: 12px;
        }

        /* Date range: full row */
        .date-range {
          flex-wrap: wrap;
          width: 100%;
        }

        .date-range .filter-input {
          flex: 1;
          width: auto !important;
          min-width: 120px !important;
        }

        /* Stats: 2-col */
        .stats-grid {
          grid-template-columns: repeat(2, 1fr) !important;
        }
      }

      /* ── xs: ≤ 480px ───────────────────────────────────────────────────── */
      @media (max-width: 480px) {
        .content { padding: 10px; }

        .card { padding: 12px 14px; }

        .stats-grid {
          grid-template-columns: repeat(2, 1fr) !important;
          gap: 8px;
        }

        .stat-value { font-size: 20px; }
        .stat-label { font-size: 10px; }

        .topbar-right .btn,
        .topbar-right .btn-sm { font-size: 12px; padding: 5px 10px; }

        .page-title  { font-size: 14px; }
        .card-title  { font-size: 14px; }

        table th,
        table td { padding: 7px 8px; font-size: 12px; }

        .form-grid { gap: 10px; }

        /* Date range: stack each input */
        .date-range {
          flex-direction: column;
        }

        .date-range .filter-input {
          width: 100% !important;
        }

        .date-range-sep { display: none; }
      }
    </style>
  </head>

  <body>

    <div class="sidebar-overlay" id="sidebar-overlay"></div>
    <aside class="sidebar" id="sidebar">
      <div class="sidebar-brand">
        <div class="brand-icon">👂</div>
        <div class="brand-text">
          <div class="brand-name">EarWax CRM</div>
          <div class="brand-sub">Course Management</div>
        </div>
        <button class="sidebar-collapse-btn" id="sidebar-collapse-btn" title="Collapse sidebar">&#9664;</button>
      </div>

      <nav class="sidebar-nav">

        <a href="index.php" class="nav-item <?= $activePage === 'dashboard' ? 'active' : '' ?>" title="Dashboard">
          <span class="icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor">
              <rect x="3" y="3" width="7" height="7" rx="1" />
              <rect x="14" y="3" width="7" height="7" rx="1" />
              <rect x="3" y="14" width="7" height="7" rx="1" />
              <rect x="14" y="14" width="7" height="7" rx="1" />
            </svg></span>
          <span class="nav-label">Dashboard</span>
        </a>

        <div class="nav-group">Operations</div>

        <a href="appointments.php?view=upcoming" class="nav-item <?= $activePage === 'appointments' ? 'active' : '' ?>" title="Appointments">
          <span class="icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <rect x="3" y="4" width="18" height="18" rx="2" ry="2" />
              <line x1="16" y1="2" x2="16" y2="6" />
              <line x1="8" y1="2" x2="8" y2="6" />
              <line x1="3" y1="10" x2="21" y2="10" />
            </svg></span>
          <span class="nav-label">Appointments</span>
        </a>

        <a href="courses.php" class="nav-item <?= $activePage === 'courses' ? 'active' : '' ?>" title="Courses">
          <span class="icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/>
              <path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/>
            </svg></span>
          <span class="nav-label">Courses</span>
        </a>

        <a href="shipping.php" class="nav-item <?= $activePage === 'shipping' ? 'active' : '' ?>" title="Shipping">
          <span class="icon">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <rect x="1" y="3" width="15" height="13" rx="2" ry="2"/>
              <line x1="16" y1="8" x2="20" y2="8"/>
              <line x1="23" y1="11" x2="20" y2="8"/>
              <line x1="23" y1="16" x2="16" y2="16"/>
              <line x1="23" y1="16" x2="23" y2="11"/>
              <circle cx="5.5" cy="18.5" r="2.5"/>
              <circle cx="18.5" cy="18.5" r="2.5"/>
            </svg>
          </span>
          <span class="nav-label">Shipping</span>
        </a>

        <div class="nav-group">Leads</div>

        <a href="form_leads.php" class="nav-item <?= $activePage === 'form-leads' ? 'active' : '' ?>" title="Form Leads">
          <span class="icon">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" />
              <polyline points="14 2 14 8 20 8" />
              <line x1="16" y1="13" x2="8" y2="13" />
              <line x1="16" y1="17" x2="8" y2="17" />
              <polyline points="10 9 9 9 8 9" />
            </svg>
          </span>
          <span class="nav-label">Form Leads</span>
        </a>

        <a href="leads.php" class="nav-item <?= in_array($activePage, ['leads', 'leads-new']) ? 'active' : '' ?>" title="Order Leads">
          <span class="icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/>
              <line x1="3" y1="6" x2="21" y2="6"/>
              <path d="M16 10a4 4 0 0 1-8 0"/>
            </svg></span>
          <span class="nav-label">Order Leads</span>
        </a>

        <div class="nav-group">Automation</div>

        <a href="email_templates.php" class="nav-item <?= in_array($activePage, ['email-automation', 'email-logs']) ? 'active' : '' ?>" title="Email">
          <span class="icon">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/>
              <polyline points="22,6 12,13 2,6"/>
            </svg>
          </span>
          <span class="nav-label">Email</span>
        </a>

        <a href="sms_templates.php" class="nav-item <?= in_array($activePage, ['sms-automation', 'sms-logs']) ? 'active' : '' ?>" title="SMS">
          <span class="icon">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>
            </svg>
          </span>
          <span class="nav-label">SMS</span>
        </a>

        <div class="nav-sep"></div>

        <a href="woo_products.php" class="nav-item <?= $activePage === 'products' ? 'active' : '' ?>" title="Products">
          <span class="icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z" />
              <polyline points="3.27 6.96 12 12.01 20.73 6.96" />
              <line x1="12" y1="22.08" x2="12" y2="12" />
            </svg></span>
          <span class="nav-label">Products</span>
        </a>

        <a href="reports.php" class="nav-item <?= $activePage === 'reports' ? 'active' : '' ?>" title="Reports">
          <span class="icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor">
              <rect x="2" y="13" width="4" height="9" rx="1" />
              <rect x="9" y="8" width="4" height="14" rx="1" />
              <rect x="16" y="3" width="4" height="19" rx="1" />
            </svg></span>
          <span class="nav-label">Reports</span>
        </a>

        <a href="settings.php" class="nav-item <?= $activePage === 'settings' ? 'active' : '' ?>" title="Settings">
          <span class="icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor">
              <path d="M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6z" />
              <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z" />
            </svg></span>
          <span class="nav-label">Settings</span>
        </a>

      </nav>

      <div class="sidebar-footer">
        <div class="account-menu" id="account-menu">
          <div class="account-dropdown">
            <a href="logout.php" class="btn-logout">🚪 Sign Out</a>
          </div>
          <div class="user-info" id="account-toggle" title="Account">
            <div class="user-avatar"><?= strtoupper(substr($user['full_name'] ?? 'A', 0, 1)) ?></div>
            <div class="user-details">
              <div class="user-name"><?= clean($user['full_name'] ?? 'Admin') ?></div>
              <div class="user-role"><?= ucfirst($user['role'] ?? 'admin') ?></div>
            </div>
            <span class="account-chevron">▲</span>
          </div>
        </div>
      </div>
      <script>
        document.addEventListener('DOMContentLoaded', function () {
          /* ── Account dropdown ────────────────────────────────────────────── */
          var menu = document.getElementById('account-menu');
          var toggle = document.getElementById('account-toggle');
          toggle.addEventListener('click', function (e) { e.stopPropagation(); menu.classList.toggle('open'); });
          document.addEventListener('click', function () { menu.classList.remove('open'); });

          /* ── Sidebar collapse (desktop + mobile) ────────────────────────── */
          var collapseBtn = document.getElementById('sidebar-collapse-btn');
          var overlay = document.getElementById('sidebar-overlay');

          function isMobile() { return window.innerWidth <= 768; }
          function collapse() { document.body.classList.add('sidebar-collapsed'); }
          function expand() { document.body.classList.remove('sidebar-collapsed'); }

          /* Initial state */
          if (isMobile()) {
            collapse(); /* always start icon-only on mobile */
          } else if (localStorage.getItem('sidebarCollapsed') === '1') {
            collapse();
          }

          /* Hamburger toggle (mobile topbar button) */
          var toggleBtn = document.getElementById('sidebar-toggle');
          if (toggleBtn) {
            toggleBtn.addEventListener('click', function (e) {
              e.stopPropagation();
              document.body.classList.toggle('sidebar-collapsed');
            });
          }

          /* Collapse button (desktop only) */
          if (collapseBtn) {
            collapseBtn.addEventListener('click', function (e) {
              e.stopPropagation();
              var collapsed = document.body.classList.toggle('sidebar-collapsed');
              if (!isMobile()) localStorage.setItem('sidebarCollapsed', collapsed ? '1' : '0');
            });
          }

          /* Overlay click → collapse (dismiss expanded mobile sidebar) */
          if (overlay) overlay.addEventListener('click', collapse);

          /* Escape key → collapse */
          document.addEventListener('keydown', function (e) { if (e.key === 'Escape') collapse(); });

          /* On resize to mobile → force collapse */
          window.addEventListener('resize', function () { if (isMobile()) collapse(); });
        });
      </script>
    </aside>

    <div class="main">
      <div class="topbar">
        <button class="sidebar-toggle" id="sidebar-toggle" aria-label="Toggle sidebar">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
            <line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/>
          </svg>
        </button>
        <h1 class="page-title"><?= $pageTitle ?: CRM_TITLE ?></h1>
        <div class="topbar-right"><?= $topbarRight ?></div>
      </div>
      <div class="content">

        <?php
        if ($flash): ?>
          <div class="flash <?= $flash['type'] ?>" id="flash-msg">
            <?= $flash['type'] === 'success' ? '✓' : ($flash['type'] === 'error' ? '✕' : 'ℹ') ?>
            <?= htmlspecialchars($flash['message']) ?>
          </div>
          <script>
            (function() {
              var el = document.getElementById('flash-msg');
              if (!el) return;
              // Auto-dismiss: 3s for success, 6s for error/info
              var delay = el.classList.contains('success') ? 3000 : 6000;
              setTimeout(function() {
                el.style.opacity = '0';
                el.style.maxHeight = '0';
                el.style.marginBottom = '0';
                el.style.padding = '0';
              }, delay);
            })();
          </script>
          <?php
        endif;
}

function renderFooter(): void
{
  echo '</div></div></body></html>';
}