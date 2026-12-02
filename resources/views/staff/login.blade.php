@extends('layout', ['auth' => true])
@section('title', 'Masuk staf')
@section('content')
    <div class="auth-shell">
        <section class="auth-intro">
            <span class="brand inverse">
                <span class="brand-mark"><img src="{{ asset('design/ticket.svg') }}" alt=""></span>
                <span><strong>Antrean Digital</strong><small>Bu Andika · Kuta</small></span>
            </span>
            <div class="auth-intro-copy">
                <span class="eyebrow">RUANG KERJA STAF</span>
                <h1>Antrean rapi,<br>layanan cepat.</h1>
                <p>Kelola panggilan, kedatangan, dan operasional antrean restoran.</p>
            </div>
            <small class="auth-intro-foot">Akses internal · Nasi Pedas Bu Andika</small>
        </section>

        <section class="auth-panel">
            <div class="auth-panel-head">
                <span class="eyebrow">SELAMAT DATANG</span>
                <h2>Masuk staf</h2>
                <p class="lead">Masuk untuk mengelola antrean pelanggan.</p>
            </div>
            <form method="post" action="{{ route('login.store') }}" class="auth-form">
                @csrf
                <label for="email">Email staf</label>
                <input id="email" type="email" name="email" autocomplete="username" value="{{ old('email') }}" required autofocus @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>
                @error('email')<p id="email-error" class="field-error">{{ $message }}</p>@enderror

                <label for="password">Kata sandi</label>
                <div class="password-field">
                    <input id="password" type="password" name="password" autocomplete="current-password" required @error('password') aria-invalid="true" aria-describedby="password-error" @enderror>
                    <button type="button" class="password-toggle" data-password-toggle="password" aria-controls="password" aria-pressed="false" aria-label="Tampilkan kata sandi">Lihat</button>
                </div>
                @error('password')<p id="password-error" class="field-error">{{ $message }}</p>@enderror
                <button class="button full join-button" data-loading-label="Memeriksa akun…">Masuk ke dasbor</button>
            </form>
            <p class="fine-print auth-fine-print">Akses khusus petugas restoran. Hubungi pengelola jika Anda belum memiliki akun.</p>
            <a class="back-link auth-back-link" href="{{ route('home') }}">← Kembali ke halaman pelanggan</a>
        </section>
    </div>
@endsection
