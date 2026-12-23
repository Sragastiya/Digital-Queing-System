<?php

use App\Models\QueueTicket;
use App\Models\User;
use App\Services\DemoQueueSeederService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

Artisan::command('pbl:staff {email} {--name=Staf restoran}', function () {
    $email = $this->argument('email');
    if (Validator::make(['email' => $email], ['email' => 'required|email|max:255'])->fails()) {
        $this->error('Alamat email tidak valid.');

        return 1;
    }
    if (User::where('email', $email)->exists()) {
        $this->error('Akun sudah ada; akun tidak diubah.');

        return 1;
    }
    $password = $this->secret('Kata sandi baru (minimal 12 karakter)');
    if (! is_string($password) || strlen($password) < 12) {
        $this->error('Gunakan minimal 12 karakter.');

        return 1;
    }
    User::create(['name' => $this->option('name'), 'email' => $email, 'password' => Hash::make($password)]);
    $this->info('Akun staf dibuat.');
})->purpose('Buat akun staf tanpa menyimpan kata sandi di command history');

Artisan::command('pbl:demo-seed {--fresh : Hapus tiket dan riwayat lama sebelum mengisi data demo} {--save-links : Simpan tautan tiket demo ke storage/local/demo-links.txt (diabaikan Git)}', function (DemoQueueSeederService $seeder) {
    if (app()->environment('production')) {
        $this->error('Perintah data demo tidak diizinkan pada lingkungan production.');

        return 1;
    }

    $fresh = (bool) $this->option('fresh');
    if (! $fresh && QueueTicket::exists()) {
        $this->error('Tabel antrean sudah berisi data. Gunakan --fresh untuk mengganti data demo (akun staf tetap dipertahankan).');

        return 1;
    }

    $result = $seeder->seed($fresh);
    $this->info(sprintf(
        'Data demo sintetis siap: %d tiket (%d Makan di Tempat, %d Bawa Pulang). Akun staf tidak diubah.',
        $result['total_tickets'],
        $result['dine_in_tickets'],
        $result['takeaway_tickets'],
    ));
    $this->line('EWMA dinamis aktif, kuota 20/15, kapasitas Bawa Pulang 3, dan ringkasan per jam hari ini terisi.');

    if ($this->option('save-links')) {
        $dir = storage_path('local');
        File::ensureDirectoryExists($dir);
        $path = $dir.DIRECTORY_SEPARATOR.'demo-links.txt';
        $lines = ['# Synthetic demo ticket links (do not commit or share publicly)'];
        foreach ($result['active_links'] as $item) {
            $lines[] = sprintf(
                '%s [%s | %s] %s -> %s',
                $item['number'],
                $item['service'],
                $item['status'],
                $item['name'],
                route('ticket.show', ['token' => $item['token']]),
            );
        }
        file_put_contents($path, implode(PHP_EOL, $lines).PHP_EOL);
        @chmod($path, 0600);
        $this->info('Tautan tiket demo disimpan secara privat ke storage/local/demo-links.txt.');
    }

    return 0;
})->purpose('Isi data antrean sintetis untuk latihan dan demo presentasi');
