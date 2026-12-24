<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>@yield('title', __('queue.layout.default_title')) · Bu Andika</title>
    <link rel="stylesheet" href="{{ asset('app.css') }}?v={{ filemtime(public_path('app.css')) }}">
    <script>window.PBL_I18N = <?= json_encode(__('queue.js'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;</script>
    <script src="{{ asset('app.js') }}?v={{ filemtime(public_path('app.js')) }}" defer></script>
</head>
<body class="{{ ($auth ?? false) ? 'auth-app' : (($staff ?? false) ? 'staff-app' : 'customer-app') }}">
<a class="skip-link" href="#main">{{ __('queue.layout.skip_link') }}</a>
@if($staff ?? false)
    <script>try{if(localStorage.getItem('pbl_sidebar_collapsed')==='1'){document.body.classList.add('is-sidebar-collapsed','is-sidebar-init');}}catch{}</script>
    <aside class="sidebar" id="staff-sidebar" aria-label="Ruang kerja staf">
        <div class="sidebar-head">
            <a class="brand inverse" href="{{ route('staff.index') }}" data-reset-staff-tab>
                <span class="brand-mark"><img src="{{ asset('design/ticket.svg') }}" alt=""></span>
                <span><strong>Antrean Digital</strong><small>Bu Andika · Kuta</small></span>
            </a>
            <button type="button" class="sidebar-toggle" data-sidebar-toggle aria-expanded="true" aria-controls="staff-sidebar" aria-label="{{ __('queue.js.sidebar_toggle_hide') }}">
                <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">
                    <path d="M4 6h16M4 12h16M4 18h16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                </svg>
            </button>
        </div>
        <p class="eyebrow">RUANG KERJA</p>
        <nav aria-label="Navigasi staf">
            <div class="sidebar-links">
                <a class="sidebar-link{{ request()->routeIs('staff.index') ? ' nav-active' : '' }}" href="{{ route('staff.index') }}" @if(request()->routeIs('staff.index')) aria-current="page" id="tab-queue" data-staff-tab="queue" @endif data-reset-staff-tab title="Kelola antrean">
                    <img src="{{ asset('design/queue.svg') }}" alt=""> <span class="nav-label">Kelola antrean</span>
                </a>
                <a class="sidebar-link{{ request()->routeIs('staff.summary') ? ' nav-active' : '' }}" href="{{ route('staff.summary') }}" @if(request()->routeIs('staff.summary')) aria-current="page" @endif title="Ringkasan per jam">
                    <img src="{{ asset('design/summary.svg') }}" alt=""> <span class="nav-label">Ringkasan per jam</span>
                </a>
                <a class="sidebar-link{{ request()->routeIs('staff.qr') ? ' nav-active' : '' }}" href="{{ route('staff.qr') }}" @if(request()->routeIs('staff.qr')) aria-current="page" @endif title="Kode QR pendaftaran">
                    <img src="{{ asset('design/qr.svg') }}" alt=""> <span class="nav-label">Kode QR</span>
                </a>
            </div>
            @if(request()->routeIs('staff.index'))
                <span class="nav-section-label">Pengaturan</span>
                <div class="staff-nav-tabs" role="tablist" aria-orientation="vertical" aria-label="Pengaturan antrean">
                    <button type="button" class="nav-item" id="tab-hours" role="tab" aria-selected="false" aria-controls="panel-hours" tabindex="0" data-staff-tab="hours" title="Jam pendaftaran">
                        <img src="{{ asset('design/gear.svg') }}" alt=""> <span class="nav-label">Jam pendaftaran</span>
                    </button>
                    <button type="button" class="nav-item" id="tab-quota" role="tab" aria-selected="false" aria-controls="panel-quota" tabindex="-1" data-staff-tab="quota" title="Kuota & kapasitas">
                        <img src="{{ asset('design/ticket.svg') }}" alt=""> <span class="nav-label">Kuota &amp; kapasitas</span>
                    </button>
                    <button type="button" class="nav-item" id="tab-estimate" role="tab" aria-selected="false" aria-controls="panel-estimate" tabindex="-1" data-staff-tab="estimate" title="Perkiraan tunggu">
                        <img src="{{ asset('design/clock.svg') }}" alt=""> <span class="nav-label">Perkiraan tunggu</span>
                    </button>
                    <button type="button" class="nav-item" id="tab-autocall" role="tab" aria-selected="false" aria-controls="panel-autocall" tabindex="-1" data-staff-tab="autocall" title="Panggilan otomatis">
                        <img src="{{ asset('design/megaphone.svg') }}" alt=""> <span class="nav-label">Panggilan otomatis</span>
                    </button>
                </div>
            @endif
        </nav>
        <div class="staff-identity">
            <div><strong>{{ auth()->user()->name }}</strong><small>Petugas antrean</small></div>
            <form method="post" action="{{ route('staff.logout') }}"
                  data-confirm="{{ __('queue.layout.logout_confirm') }}"
                  data-confirm-copy="{{ __('queue.layout.logout_confirm_copy') }}"
                  data-confirm-kind="logout"
                  data-confirm-label="{{ __('queue.layout.logout_confirm_label') }}">
                @csrf
                <button class="logout" data-loading-label="{{ __('queue.layout.logout_loading') }}">{{ __('queue.layout.logout') }}</button>
            </form>
        </div>
    </aside>
    <div class="staff-workspace">
        <header class="topbar">
            <div class="topbar-left">
                <span>Nasi Pedas Bu Andika / Cabang Utama</span>
            </div>
            <a href="{{ route('home') }}">Halaman pelanggan ↗</a>
        </header>
@elseif(!($auth ?? false))
    <header class="customer-header">
        <div class="customer-header-inner">
            <a class="brand" href="{{ route('home') }}">
                <span class="brand-mark"><img src="{{ asset('design/ticket.svg') }}" alt=""></span>
                <span><strong>Nasi Pedas Bu Andika</strong><small>{{ __('queue.layout.branch') }}</small></span>
            </a>
            <div class="lang-switcher" role="group" aria-label="{{ __('queue.layout.lang_label') }}">
                @foreach(['id' => 'ID', 'en' => 'EN'] as $code => $label)
                    <form method="post" action="{{ route('locale.switch') }}">
                        @csrf
                        <input type="hidden" name="locale" value="{{ $code }}">
                        <input type="hidden" name="redirect_to" value="{{ request()->getRequestUri() }}">
                        <button type="submit" class="lang-button {{ app()->getLocale() === $code ? 'is-active' : '' }}" aria-pressed="{{ app()->getLocale() === $code ? 'true' : 'false' }}">{{ $label }}</button>
                    </form>
                @endforeach
            </div>
        </div>
    </header>
@endif

<main id="main" tabindex="-1" class="{{ ($auth ?? false) ? 'auth-main' : (($staff ?? false) ? 'staff-main' : 'customer-main') }}">
    @if(session('notice'))
        <div class="notice" role="status">{{ session('notice') }}</div>
    @endif
    @if($errors->any())
        <div class="errors" role="alert" tabindex="-1" data-error-summary>
            <strong>{{ __('queue.layout.error_heading') }}</strong>
            <ul>
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif
    <p id="form-state" class="form-state" role="status" aria-live="polite" hidden></p>
    @yield('content')
</main>

@if($staff ?? false)
    </div>
@elseif(!($auth ?? false))
    <footer class="customer-footer">
        <p>{{ __('queue.layout.footer_note') }}</p>
        <small>{{ __('queue.layout.footer_privacy') }}</small>
        @auth
            <a href="{{ route('staff.index') }}">{{ __('queue.layout.staff_dashboard') }}</a>
        @else
            @unless(request()->routeIs('login'))
                <a href="{{ route('login') }}">{{ __('queue.layout.staff_login') }}</a>
            @endunless
        @endauth
    </footer>
@endif

<dialog id="confirm-dialog" aria-labelledby="confirm-title" aria-describedby="confirm-copy confirm-reason">
    <span class="dialog-eyebrow">{{ __('queue.layout.dialog_eyebrow') }}</span>
    <h2 id="confirm-title">{{ __('queue.layout.dialog_title') }}</h2>
    <p id="confirm-copy">{{ __('queue.layout.dialog_copy') }}</p>
    <p id="confirm-reason" class="confirmation-reason" hidden></p>
    <div class="dialog-actions">
        <button type="button" class="button secondary" data-close-dialog autofocus>{{ __('queue.layout.dialog_back') }}</button>
        <button type="button" class="button danger" id="confirm-submit">{{ __('queue.layout.dialog_confirm') }}</button>
    </div>
</dialog>
</body>
</html>
