<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Validasi ketat: Jika belum login atau rolenya bukan admin, tendang keluar!
if (!isset($_SESSION['username']) || $_SESSION['role'] !== 'admin') {
    header("Location: index.php");
    exit;
}
include 'koneksi.php';

$pesan = "";

// 1. Logika Tambah Satuan (Manual)
if (isset($_POST['tambah_manual'])) {
    $nama           = mysqli_real_escape_string($koneksi, $_POST['nama_perangkat']);
    $jenis          = $_POST['jenis'];
    
    $ip_raw         = trim($_POST['ip_address']);
    $ip_address     = !empty($ip_raw) ? "'" . mysqli_real_escape_string($koneksi, $ip_raw) . "'" : "NULL";
    
    $kap_raw        = trim($_POST['kapasitas_port']);
    $kapasitas_port = !empty($kap_raw) ? "'" . mysqli_real_escape_string($koneksi, $kap_raw) . "'" : "NULL";
    
    $parent_id      = !empty($_POST['parent_id']) ? intval($_POST['parent_id']) : "NULL";
    $latitude       = mysqli_real_escape_string($koneksi, $_POST['latitude']);
    $longitude      = mysqli_real_escape_string($koneksi, $_POST['longitude']);

    $query = "INSERT INTO perangkat (nama_perangkat, jenis, ip_address, kapasitas_port, parent_id, latitude, longitude) 
              VALUES ('$nama', '$jenis', $ip_address, $kapasitas_port, $parent_id, '$latitude', '$longitude')";
    
    if (mysqli_query($koneksi, $query)) {
        $pesan = "<div class='alert alert-success'>Perangkat berhasil ditambahkan!</div>";
    } else {
        $pesan = "<div class='alert alert-danger'>Gagal: " . mysqli_error($koneksi) . "</div>";
    }
}

// 2. Logika Import File CSV (MENGGANTI seluruh data lama)
// Seluruh file diperiksa dulu. Data lama baru dihapus jika semua baris valid.
function bacaCsv($file, &$errors) {
    $handle = fopen($file, "r");
    if (!$handle) {
        $errors[] = "File CSV tidak bisa dibaca.";
        return [];
    }

    // Excel dengan pengaturan Indonesia biasanya memakai pemisah titik koma
    $header = (string) fgets($handle);
    $pemisah = substr_count($header, ';') > substr_count($header, ',') ? ';' : ',';

    $rows = [];
    $baris = 1;
    while (($data = fgetcsv($handle, 0, $pemisah, '"', "\\")) !== false) {
        $baris++;
        $data = array_map(function ($v) { return trim((string) $v); }, $data);
        if (implode('', $data) === '') continue; // lewati baris kosong

        if (count($data) < 7) {
            $errors[] = "Baris $baris: jumlah kolom kurang dari 7.";
            continue;
        }

        list($nama, $jenis, $ip, $kapasitas, $parent, $lat, $lng) = $data;
        $lat = str_replace(',', '.', $lat);
        $lng = str_replace(',', '.', $lng);

        if ($nama === '' || $jenis === '') $errors[] = "Baris $baris: nama dan jenis wajib diisi.";
        if (!is_numeric($lat) || !is_numeric($lng)) $errors[] = "Baris $baris: latitude/longitude harus angka.";
        if ($parent === '-' || $parent === '0') $parent = '';
        if ($parent !== '' && !ctype_digit($parent)) $errors[] = "Baris $baris: parent_id harus angka.";

        $rows[] = [
            'baris'     => $baris,
            'nama'      => $nama,
            'jenis'     => $jenis,
            'ip'        => ($ip === '' || $ip === '-') ? null : $ip,
            'kapasitas' => ($kapasitas === '' || $kapasitas === '-') ? null : $kapasitas,
            'parent'    => $parent === '' ? null : (int) $parent,
            'lat'       => $lat,
            'lng'       => $lng,
        ];
    }
    fclose($handle);

    if (!$rows && !$errors) $errors[] = "File CSV tidak berisi data.";

    // parent_id = nomor urut baris data di CSV (baris data pertama = 1)
    $total = count($rows);
    foreach ($rows as $i => $r) {
        $p = $r['parent'];
        $langkah = 0;
        while ($p !== null && $p >= 1 && $p <= $total && $langkah <= $total) {
            $p = $rows[$p - 1]['parent'];
            $langkah++;
        }
        if ($p !== null && ($p < 1 || $p > $total)) {
            if ($langkah === 0) $errors[] = "Baris {$r['baris']}: parent_id $p tidak ada (data hanya 1 sampai $total).";
        } elseif ($langkah > $total) {
            $errors[] = "Baris {$r['baris']}: parent_id berputar (induk saling menunjuk).";
        }
    }

    return $rows;
}

function gantiDataPerangkat($koneksi, $rows) {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    mysqli_begin_transaction($koneksi);
    try {
        // Catat pemilik log gangguan berdasarkan nama, karena ID akan berubah
        $logs = [];
        $res = mysqli_query($koneksi, "SELECT l.id, p.nama_perangkat FROM log_gangguan l JOIN perangkat p ON p.id = l.perangkat_id");
        while ($l = mysqli_fetch_assoc($res)) $logs[] = $l;

        mysqli_query($koneksi, "DELETE FROM perangkat");

        $stmt = mysqli_prepare($koneksi, "INSERT INTO perangkat (id, nama_perangkat, jenis, ip_address, kapasitas_port, parent_id, latitude, longitude) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $idBaru = [];
        foreach ($rows as $i => $r) {
            $id = $i + 1;
            mysqli_stmt_bind_param($stmt, "issssiss", $id, $r['nama'], $r['jenis'], $r['ip'], $r['kapasitas'], $r['parent'], $r['lat'], $r['lng']);
            mysqli_stmt_execute($stmt);
            $idBaru[mb_strtolower($r['nama'])] = $id;
        }

        // Pindahkan log ke ID baru. Perangkat yang sudah tidak ada: ID 0 (log tetap tersimpan)
        $stmtLog = mysqli_prepare($koneksi, "UPDATE log_gangguan SET perangkat_id = ? WHERE id = ?");
        foreach ($logs as $l) {
            $id = $idBaru[mb_strtolower(trim($l['nama_perangkat']))] ?? 0;
            mysqli_stmt_bind_param($stmtLog, "ii", $id, $l['id']);
            mysqli_stmt_execute($stmtLog);
        }

        mysqli_commit($koneksi);
    } catch (Throwable $e) {
        mysqli_rollback($koneksi);
        throw $e;
    }
}

if (isset($_POST['import_csv'])) {
    if (isset($_FILES['file_csv']['name']) && $_FILES['file_csv']['error'] === 0) {
        $errors = [];
        $rows = bacaCsv($_FILES['file_csv']['tmp_name'], $errors);

        if (!$errors) {
            try {
                gantiDataPerangkat($koneksi, $rows);
                $pesan = "<div class='alert alert-success'>Data lama sudah diganti. " . count($rows) . " perangkat diimport dari CSV.</div>";
            } catch (Throwable $e) {
                $errors[] = $e->getMessage();
            }
        }

        if ($errors) {
            $daftar = implode('<br>', array_map('htmlspecialchars', array_slice($errors, 0, 10)));
            $pesan = "<div class='alert alert-danger'>Import dibatalkan, data lama tidak berubah.<br>$daftar</div>";
        }
    } else {
        $pesan = "<div class='alert alert-danger'>Gagal mengupload file CSV.</div>";
    }
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kelola Perangkat - Telkom Bungo</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --telkom-red: #cc0000;
            --telkom-dark: #111827;
            --bg-canvas: #f3f4f6;
            --card-surface: #ffffff;
            --text-primary: #1f2937;
            --text-secondary: #4b5563;
            --text-muted: #9ca3af;
            --border-subtle: #e5e7eb;
            --input-bg: #ffffff;
        }

        [data-theme="dark"] {
            --telkom-red: #ef4444;
            --telkom-dark: #0f172a;
            --bg-canvas: #0b0f19;
            --card-surface: #131d31;
            --text-primary: #f3f4f6;
            --text-secondary: #9ca3af;
            --text-muted: #6b7280;
            --border-subtle: #1e293b;
            --input-bg: #0f172a;
        }

        body { 
            font-family: 'Plus Jakarta Sans', sans-serif; 
            background: var(--bg-canvas); 
            color: var(--text-primary);
            padding: 30px 20px; 
            margin: 0; 
            -webkit-font-smoothing: antialiased;
            transition: background-color 0.2s ease, color 0.2s ease;
        }

        .wrapper {
            max-width: 650px; 
            margin: 0 auto;
        }

        .header-nav-flex {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
        }

        /* Tombol Kembali dengan Ikon Panah SVG Tebal */
        .btn-kembali { 
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 8px 14px;
            background: var(--card-surface);
            border: 1px solid var(--border-subtle);
            border-radius: 8px;
            color: var(--text-secondary); 
            text-decoration: none; 
            font-weight: 600; 
            font-size: 13px;
            box-shadow: 0 1px 2px rgba(0,0,0,0.02);
            transition: all 0.2s ease;
        }
        .btn-kembali .arrow-icon {
            transition: transform 0.2s ease;
        }
        .btn-kembali:hover { 
            color: var(--telkom-red); 
            border-color: var(--telkom-red);
            background: rgba(204, 0, 0, 0.04);
        }
        .btn-kembali:hover .arrow-icon {
            transform: translateX(-3px);
        }

        .theme-toggle-btn {
            background: var(--card-surface);
            border: 1px solid var(--border-subtle);
            padding: 8px 14px;
            border-radius: 8px;
            cursor: pointer;
            font-size: 13px;
            font-weight: 600;
            color: var(--text-primary);
            font-family: 'Plus Jakarta Sans', sans-serif;
            transition: background 0.15s ease;
        }
        .theme-toggle-btn:hover { background: var(--border-subtle); }

        .card { 
            background: var(--card-surface); 
            padding: 28px 32px; 
            border-radius: 12px; 
            border: 1px solid var(--border-subtle);
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.02), 0 2px 4px -1px rgba(0, 0, 0, 0.02);
            margin-bottom: 24px; 
            transition: background-color 0.2s ease, border-color 0.2s ease;
        }

        h3 { 
            color: var(--text-primary); 
            margin-top: 0; 
            font-size: 17px;
            font-weight: 700;
            border-left: 4px solid var(--telkom-red);
            padding-left: 10px;
            margin-bottom: 20px;
        }

        label { 
            display: block; 
            margin-top: 14px; 
            font-weight: 600; 
            font-size: 12px; 
            color: var(--text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.04em;
        }

        input, select { 
            width: 100%; 
            padding: 10px 14px; 
            margin-top: 6px; 
            border: 1px solid var(--border-subtle); 
            border-radius: 8px; 
            box-sizing: border-box; 
            font-family: 'Plus Jakarta Sans', sans-serif;
            font-size: 13px;
            color: var(--text-primary);
            background: var(--input-bg);
            transition: border-color 0.15s ease, box-shadow 0.15s ease, background-color 0.2s ease;
            outline: none;
        }

        input:focus, select:focus {
            border-color: var(--telkom-red);
            box-shadow: 0 0 0 3px rgba(204, 0, 0, 0.1);
        }

        input[type="file"] {
            padding: 8px;
            background: var(--bg-canvas);
            cursor: pointer;
        }

        .btn-submit { 
            background: var(--telkom-red); 
            color: white; 
            padding: 12px 18px; 
            border: none; 
            border-radius: 8px; 
            font-weight: 600; 
            font-size: 13px;
            cursor: pointer; 
            margin-top: 22px; 
            width: 100%; 
            font-family: 'Plus Jakarta Sans', sans-serif;
            transition: background 0.15s ease, transform 0.1s ease;
            box-shadow: 0 2px 4px rgba(204, 0, 0, 0.2);
        }
        .btn-submit:hover { background: #b30000; }
        .btn-submit:active { transform: scale(0.99); }

        .btn-import {
            background: #2563eb;
            box-shadow: 0 2px 4px rgba(37, 99, 235, 0.2);
        }
        .btn-import:hover { background: #1d4ed8; }

        .alert {
            padding: 12px 16px;
            border-radius: 8px;
            font-size: 13px;
            margin-bottom: 16px;
            font-weight: 500;
        }
        .alert-success { background: rgba(16, 185, 129, 0.2); color: #34d399; border: 1px solid rgba(16, 185, 129, 0.3); }
        .alert-danger { background: rgba(239, 68, 68, 0.2); color: #f87171; border: 1px solid rgba(239, 68, 68, 0.3); }

        p.desc {
            font-size: 13px; 
            color: var(--text-secondary); 
            line-height: 1.5;
            margin-top: 0;
            margin-bottom: 16px;
        }
    </style>
</head>
<body>

    <div class="wrapper">
        <div class="header-nav-flex">
            <!-- Tombol Kembali dengan Ikon Panah SVG Tebal -->
            <a href="index.php" class="btn-kembali">
                <svg class="arrow-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round">
                    <line x1="19" y1="12" x2="5" y2="12"></line>
                    <polyline points="12 19 5 12 12 5"></polyline>
                </svg>
                Kembali ke Peta Utama
            </a>
            <button class="theme-toggle-btn" onclick="toggleTheme()" id="themeToggleBtn">Mode Gelap</button>
        </div>

        <!-- FORM 1: TAMBAH SATUAN MANUAL -->
        <div class="card">
            <h3>Tambah Perangkat / Node Manual</h3>
            <?= $pesan; ?>
            <form action="" method="POST">
                <label>Nama Perangkat / ODP / ODC:</label>
                <input type="text" name="nama_perangkat" required placeholder="Contoh: ODP-BNG-FA/01">

                <label>Jenis Perangkat:</label>
                <select name="jenis" required>
                    <option value="Router">Router</option>
                    <option value="Switch">Switch</option>
                    <option value="Access Point">Access Point</option>
                    <option value="OLT">OLT</option>
                    <option value="ODC">ODC</option>
                    <option value="ODP">ODP</option>
                </select>

                <label>IP Address (Kosongkan jika ODC/ODP pasif):</label>
                <input type="text" name="ip_address" placeholder="Contoh: 192.168.1.1 (Opsional)">

                <label>Kapasitas Port / Splitter:</label>
                <input type="text" name="kapasitas_port" placeholder="Contoh: 8 Port (Splitter 1:8)">

                <label>Terhubung Ke (Parent Induk):</label>
                <select name="parent_id">
                    <option value="">-- Pilih Induk (Parent) --</option>
                    <?php 
                    $res = mysqli_query($koneksi, "SELECT * FROM perangkat");
                    while($p = mysqli_fetch_assoc($res)){
                        echo "<option value='{$p['id']}'>{$p['nama_perangkat']} ({$p['jenis']})</option>";
                    }
                    ?>
                </select>

                <label>Latitude (Garis Lintang):</label>
                <input type="text" name="latitude" required placeholder="Contoh: -1.486200">

                <label>Longitude (Garis Bujur):</label>
                <input type="text" name="longitude" required placeholder="Contoh: 102.108500">

                <button type="submit" name="tambah_manual" class="btn-submit">Simpan Perangkat</button>
            </form>
        </div>

        <!-- FORM 2: UPLOAD / IMPORT FILE CSV -->
        <div class="card">
            <h3>Import Data Massal (File CSV)</h3>
            <p class="desc">Jika Anda memiliki data dari Excel, simpan atau <i>export</i> terlebih dahulu ke format <b>CSV (Comma Delimited)</b> lalu upload di sini.</p>
            <p class="desc"><b>Perhatian:</b> import akan <b>mengganti seluruh data perangkat lama</b>. Urutan kolom: nama, jenis, ip, kapasitas, parent_id, latitude, longitude. parent_id adalah nomor urut baris data induk (baris pertama di bawah judul = 1).</p>
            <form action="" method="POST" enctype="multipart/form-data" onsubmit="return confirm('Semua data perangkat lama akan DIHAPUS dan diganti isi file CSV ini. Lanjutkan?')">
                <label>Pilih File CSV:</label>
                <input type="file" name="file_csv" accept=".csv" required>
                <button type="submit" name="import_csv" class="btn-submit btn-import">Upload & Import Data</button>
            </form>
        </div>
    </div>

    <script>
        const currentTheme = localStorage.getItem('theme') || 'light';
        if (currentTheme === 'dark') {
            document.documentElement.setAttribute('data-theme', 'dark');
            document.getElementById('themeToggleBtn').innerHTML = 'Mode Terang';
        }

        function toggleTheme() {
            let theme = document.documentElement.getAttribute('data-theme');
            if (theme === 'dark') {
                document.documentElement.setAttribute('data-theme', 'light');
                localStorage.setItem('theme', 'light');
                document.getElementById('themeToggleBtn').innerHTML = 'Mode Gelap';
            } else {
                document.documentElement.setAttribute('data-theme', 'dark');
                localStorage.setItem('theme', 'dark');
                document.getElementById('themeToggleBtn').innerHTML = 'Mode Terang';
            }
        }
    </script>
</body>
</html>