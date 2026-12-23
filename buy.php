<?php
/**
 * ====================================================================
 * ArkPrem - AUTOMATED DIGITAL PRODUCT STORE
 * ====================================================================
 * @author      : MARSHEP OLLO
 * @copyright   : 2026 [MARSHEP OLLO X PT PACIFIC PEDIA DIGITAL]
 * @license     : STRICT ATTRIBUTION (Wajib Cantumkan Credit)
 * ====================================================================
 */
require 'config.php';
require 'core.php';
require_once __DIR__ . '/includes/premku/client.php';
require_once __DIR__ . '/includes/log_center.php';

// ============================================================
// DUAL MODE: BUYER (tanpa login) / RESELLER (login)
// ============================================================
$current_reseller = ark_reseller();
$role = $current_reseller ? 'reseller' : 'buyer';
$reseller_id = $current_reseller ? (int)$current_reseller['id'] : 0;
$is_ajax = ($_SERVER['REQUEST_METHOD'] === 'POST');

// ==============================================
// 0. HANDLE NON-POST REQUEST (BROWSER VIEW)
// ==============================================
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Method not allowed!']);
        exit;
    }

    $res_settings = mysqli_query($conn, "SELECT * FROM settings WHERE setting_key IN ('web_name', 'nomor_admin')");
    $settings = [];
    while($s = mysqli_fetch_assoc($res_settings)) { $settings[$s['setting_key']] = $s['setting_value']; }
    $web_name = $settings['web_name'] ?? 'ArkPrem';
    $nomor_admin = $settings['nomor_admin'] ?? '';
    $admin_wa_link = preg_replace('/\D+/', '', (string)$nomor_admin);
    if(substr($admin_wa_link, 0, 1) === '0') $admin_wa_link = '62' . substr($admin_wa_link, 1);
    elseif(substr($admin_wa_link, 0, 2) !== '62' && $admin_wa_link !== '') $admin_wa_link = '62' . $admin_wa_link;

    $admin_wa_formatted = '';
    if($admin_wa_link !== '') {
        $clean_digits = $admin_wa_link;
        if(substr($clean_digits, 0, 2) === '62') {
            $rest = substr($clean_digits, 2);
            if(strlen($rest) >= 9) {
                $p1 = substr($rest, 0, 3);
                $p2 = substr($rest, 3, 4);
                $p3 = substr($rest, 7);
                $admin_wa_formatted = '+62 ' . $p1 . '-' . $p2 . ($p3 ? '-' . $p3 : '');
            } else {
                $admin_wa_formatted = '+62 ' . $rest;
            }
        } else {
            $admin_wa_formatted = '+' . $clean_digits;
        }
    }
?>
<!DOCTYPE html>
<html lang="id" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pembelian - ArkPrem</title>
    
    <!-- Favicon & PWA Manifest -->
    <link rel="icon" href="logo_kit/web/favicon.ico" sizes="48x48">
    <link rel="icon" href="logo_kit/web/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="logo_kit/web/apple-touch-icon.png">
    <link rel="manifest" href="logo_kit/web/site.webmanifest">
    <meta name="theme-color" content="#FFF4E0">

    <!-- Fonts & Tailwind -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        document.documentElement.classList.add('dark');
        try { localStorage.removeItem('theme'); } catch(e) {}
    </script>
    <script>
        tailwind.config = {
            darkMode: 'class',
            theme: {
                extend: {
                    fontFamily: { sans: ['"Plus Jakarta Sans"', 'sans-serif'] },
                    colors: {
                        butter: '#FFF4E0',
                        deepTeal: { DEFAULT: '#0E9594', hover: '#0B7B7A' },
                        poppyCoral: { DEFAULT: '#ED5535', hover: '#D44425' },
                        darkSlate: { canvas: '#121212', card: '#1E1E20', cardHover: '#27272A', border: '#323236' },
                        charcoal: '#161616',
                    }
                }
            }
        }
    </script>
    <style>
        /* Tombol berisi teks putih: teal dan coral digelapkan sedikit supaya kontras teks lolos 4.5:1 */
        .bg-deepTeal { background-color: #0B7B7A !important; }
        .hover\:bg-deepTeal-hover:hover { background-color: #096A69 !important; }
        .bg-poppyCoral { background-color: #C9411F !important; }
        .hover\:bg-poppyCoral-hover:hover { background-color: #AE3719 !important; }

        /* Skala teks layar sempit: label terkecil dinaikkan supaya tidak perlu diperbesar manual */
        @media (max-width: 767px) {
            .text-\[9px\] { font-size: 10.5px !important; line-height: 1.3 !important; }
            .text-\[10px\] { font-size: 11.5px !important; line-height: 1.45 !important; }
            .text-\[11px\] { font-size: 12.5px !important; line-height: 1.5 !important; }
            .text-xs { font-size: 13px !important; line-height: 1.5 !important; }
        }
    </style>
</head>
<body class="bg-[#121212] text-white font-sans min-h-screen flex flex-col">
    <div class="flex-1 flex items-center justify-center p-4">
        <div class="max-w-md w-full bg-[#1E1E20] border border-[#323236] rounded-2xl p-8 text-center shadow-lg my-12">
            <div class="flex justify-center mb-6">
                <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" class="h-8 object-contain">
            </div>
            <h1 class="text-xl font-bold mb-2 text-white">Alur Pembelian Langsung</h1>
            <p class="text-xs text-[#A1A1AA] mb-6 leading-relaxed">
                Silakan pilih paket langganan dari katalog utama untuk memulai proses transaksi instan otomatis.
            </p>
            <a href="index.php" class="inline-flex items-center gap-2 px-6 py-2.5 rounded-lg bg-white hover:bg-gray-100 text-[#121212] text-xs font-bold transition-all shadow-sm">
                <i class="fa-solid fa-arrow-left"></i> Kembali ke Beranda
            </a>
        </div>
    </div>

    <!-- Modal Panduan Reseller -->
    <div id="modalPanduanReseller" class="fixed inset-0 z-50 hidden bg-black/60 backdrop-blur-sm flex items-center justify-center p-3 sm:p-4 overflow-y-auto">
        <div class="bg-white dark:bg-[#1E1E20] border border-deepTeal/20 dark:border-[#323236] rounded-2xl max-w-2xl w-full shadow-2xl overflow-hidden my-6 max-h-[90vh] flex flex-col transition-colors">
            <!-- Modal Header -->
            <div class="px-5 py-4 border-b border-gray-100 dark:border-[#323236] flex items-center justify-between bg-warmCream/30 dark:bg-[#1E1E20]">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-xl bg-deepTeal/10 dark:bg-deepTeal/20 text-deepTeal flex items-center justify-center font-bold">
                        <i class="fa-solid fa-store"></i>
                    </div>
                    <div>
                        <h3 class="font-extrabold text-charcoal dark:text-white text-base">Panduan Transaksi Reseller ArkPrem</h3>
                        <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA]">Panduan lengkap tata cara bertransaksi sebagai reseller</p>
                    </div>
                </div>
                <button type="button" onclick="closeInfoModal('reseller')" class="w-8 h-8 rounded-lg text-gray-400 hover:text-charcoal dark:hover:text-white hover:bg-gray-100 dark:hover:bg-[#323236] flex items-center justify-center transition-colors">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>

            <!-- Modal Body -->
            <div class="p-5 sm:p-6 overflow-y-auto space-y-5 text-xs text-charcoal dark:text-gray-300">

                <!-- Bagian 1: Persiapan Awal -->
                <div>
                    <h4 class="font-bold text-charcoal dark:text-white text-xs uppercase tracking-wider mb-3 flex items-center gap-2">
                        <i class="fa-solid fa-clipboard-check text-deepTeal"></i>
                        Persiapan Awal
                    </h4>
                    <div class="space-y-2.5">
                        <div class="p-3.5 rounded-xl border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A] flex gap-3">
                            <div class="w-7 h-7 rounded-lg bg-deepTeal/15 dark:bg-deepTeal/20 text-deepTeal font-bold text-xs flex items-center justify-center shrink-0">
                                <i class="fa-solid fa-lightbulb text-[11px]"></i>
                            </div>
                            <div>
                                <div class="font-bold text-charcoal dark:text-white text-xs mb-1">Pemahaman Produk</div>
                                <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA] leading-relaxed">Setiap reseller wajib memahami ketentuan, tipe akun (Sharing atau Private), batas perangkat, serta aturan garansi dari masing-masing layanan premium sebelum menawarkannya kepada pembeli.</p>
                            </div>
                        </div>
                        <div class="p-3.5 rounded-xl border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A] flex gap-3">
                            <div class="w-7 h-7 rounded-lg bg-deepTeal/15 dark:bg-deepTeal/20 text-deepTeal font-bold text-xs flex items-center justify-center shrink-0">
                                <i class="fa-solid fa-wallet text-[11px]"></i>
                            </div>
                            <div>
                                <div class="font-bold text-charcoal dark:text-white text-xs mb-1">Metode Pembayaran</div>
                                <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA] leading-relaxed">Disarankan bagi setiap reseller untuk memiliki akun QRIS pribadi (atau rekening maupun e-wallet aktif) guna mempermudah proses penerimaan pembayaran dari pembeli maupun saat bertransaksi di sistem ArkPrem.</p>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Bagian 2: Alur Pemesanan -->
                <div class="pt-1 border-t border-gray-100 dark:border-[#323236]">
                    <h4 class="font-bold text-charcoal dark:text-white text-xs uppercase tracking-wider mb-3 flex items-center gap-2">
                        <i class="fa-solid fa-route text-deepTeal"></i>
                        Alur Pemesanan dan Transaksi
                    </h4>
                    <div class="space-y-2.5">
                        <div class="p-3.5 rounded-xl border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A] flex gap-3">
                            <div class="w-7 h-7 rounded-lg bg-deepTeal text-white font-bold text-xs flex items-center justify-center shrink-0">1</div>
                            <div>
                                <div class="font-bold text-charcoal dark:text-white text-xs mb-1">Terima Pesanan dan Pembayaran Pembeli</div>
                                <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA] leading-relaxed">Saat pembeli ingin memesan layanan, arahkan pembayaran terlebih dahulu ke rekening, e-wallet, atau QRIS pribadi milik reseller sesuai harga jual yang telah ditentukan sendiri.</p>
                            </div>
                        </div>
                        <div class="p-3.5 rounded-xl border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A] flex gap-3">
                            <div class="w-7 h-7 rounded-lg bg-deepTeal text-white font-bold text-xs flex items-center justify-center shrink-0">2</div>
                            <div>
                                <div class="font-bold text-charcoal dark:text-white text-xs mb-1">Proses Order di Web ArkPrem</div>
                                <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA] leading-relaxed">Setelah dana dari pembeli terkonfirmasi masuk, segera buka situs resmi ArkPrem, pilih layanan yang sesuai dengan pesanan pembeli, lalu selesaikan pembayaran hingga detail akun diterima.</p>
                            </div>
                        </div>
                        <div class="p-3.5 rounded-xl border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A] flex gap-3">
                            <div class="w-7 h-7 rounded-lg bg-deepTeal text-white font-bold text-xs flex items-center justify-center shrink-0">3</div>
                            <div>
                                <div class="font-bold text-charcoal dark:text-white text-xs mb-1">Kirim Detail Akun ke Pembeli</div>
                                <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA] leading-relaxed">Teruskan rincian akun premium yang telah berhasil diproses kepada pembeli.</p>
                            </div>
                        </div>
                        <div class="p-3.5 rounded-xl border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A] flex gap-3">
                            <div class="w-7 h-7 rounded-lg bg-deepTeal text-white font-bold text-xs flex items-center justify-center shrink-0">4</div>
                            <div>
                                <div class="font-bold text-charcoal dark:text-white text-xs mb-1">Kirim Panduan dan Ketentuan</div>
                                <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA] leading-relaxed">Wajib sertakan pesan template berisi aturan penggunaan atau login serta syarat klaim garansi kepada pembeli agar terhindar dari kendala di kemudian hari, lalu transaksi selesai.</p>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Kotak Peringatan Penting -->
                <div class="p-4 rounded-xl bg-red-50 dark:bg-red-900/10 border border-red-200 dark:border-red-500/30">
                    <div class="flex items-start gap-3">
                        <div class="w-7 h-7 rounded-lg bg-red-100 dark:bg-red-500/20 text-red-500 font-bold text-xs flex items-center justify-center shrink-0 mt-0.5">
                            <i class="fa-solid fa-triangle-exclamation text-xs"></i>
                        </div>
                        <div>
                            <div class="font-bold text-red-600 dark:text-red-400 text-xs mb-1.5">Wajib Diperhatikan</div>
                            <p class="text-[11px] text-red-500 dark:text-red-300 leading-relaxed">Dilarang keras memberikan kode QRIS pembayaran dari web ArkPrem secara langsung kepada pembeli. Jika pembeli memindai QRIS ArkPrem secara langsung, nominal yang tertera adalah harga modal khusus reseller, bukan harga jual yang telah ditentukan. Hal ini akan membocorkan harga pusat dan merugikan margin keuntungan reseller sendiri.</p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Modal Footer -->
            <div class="px-5 py-3.5 border-t border-gray-100 dark:border-[#323236] flex items-center justify-end bg-warmCream/20 dark:bg-[#1E1E20]">
                <button type="button" onclick="closeInfoModal('reseller')" class="px-4 py-2 rounded-xl bg-gray-100 dark:bg-[#27272A] hover:bg-gray-200 dark:hover:bg-[#323236] text-charcoal dark:text-white border border-transparent dark:border-[#323236] text-xs font-bold transition-all">
                    Tutup
                </button>
            </div>
        </div>
    </div>

    <!-- Footer -->
    <footer class="bg-white dark:bg-darkSlate-card border-t border-deepTeal/15 dark:border-darkSlate-border mt-auto transition-colors">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 sm:py-12 md:py-16">
            <div class="grid grid-cols-1 min-[360px]:grid-cols-2 md:grid-cols-12 gap-x-6 gap-y-8 lg:gap-12 items-start text-left">
                
                <!-- Kolom 1 Kiri: Logo, Deskripsi Singkat, & Tombol WA -->
                <div class="col-span-full md:col-span-6 flex flex-col items-start text-left">
                    <div class="flex items-center gap-2 mb-3">
                        <img src="logo_kit/masters/arkprem-horizontal.svg" alt="ArkPrem" class="h-6 sm:h-7 object-contain dark:hidden">
                        <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" class="h-6 sm:h-7 object-contain hidden dark:block">
                    </div>
                    <p class="text-xs sm:text-[13px] text-gray-500 dark:text-[#A1A1AA] max-w-md leading-relaxed mb-4">
                        ArkPrem adalah platform penyedia layanan digital dan akun premium terpercaya dengan sistem transaksi otomatis 24 jam yang cepat, aman, dan hemat.
                    </p>
                    <?php if($admin_wa_link): ?>
                    <div>
                        <a href="https://wa.me/<?= htmlspecialchars($admin_wa_link) ?>" target="_blank" rel="noopener noreferrer"
                           class="w-9 h-9 sm:w-10 sm:h-10 rounded-full border border-deepTeal/30 dark:border-white/20 text-deepTeal hover:text-white dark:text-gray-300 dark:hover:text-white hover:bg-deepTeal dark:hover:bg-white dark:hover:text-darkSlate-canvas hover:border-deepTeal dark:hover:border-white flex items-center justify-center transition-all shadow-sm focus:outline-none"
                           title="Hubungi WhatsApp Admin">
                            <i class="fa-brands fa-whatsapp text-base sm:text-lg"></i>
                        </a>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Kolom 2 Tengah: LAYANAN -->
                <div class="col-span-1 md:col-span-3 flex flex-col items-start text-left">
                    <h4 class="text-xs font-extrabold uppercase tracking-widest text-charcoal dark:text-white mb-3 sm:mb-4">
                        LAYANAN
                    </h4>
                    <ul class="space-y-2.5 text-xs font-semibold text-gray-600 dark:text-gray-300">
                        <li>
                            <a href="pricelist.php" class="hover:text-deepTeal dark:hover:text-white transition-colors flex items-center gap-1.5 sm:gap-2 group text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-deepTeal dark:text-white transition-transform group-hover:translate-x-0.5 shrink-0"></i>
                                <span>Pricelist Real-Time</span>
                            </a>
                        </li>
                        <li>
                            <a href="index.php" class="hover:text-deepTeal dark:hover:text-white transition-colors flex items-center gap-1.5 sm:gap-2 group text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-deepTeal dark:text-white transition-transform group-hover:translate-x-0.5 shrink-0"></i>
                                <span>Klaim Garansi</span>
                            </a>
                        </li>
                        <li>
                            <a href="index.php" class="hover:text-deepTeal dark:hover:text-white transition-colors flex items-center gap-1.5 sm:gap-2 group text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-deepTeal dark:text-white transition-transform group-hover:translate-x-0.5 shrink-0"></i>
                                <span>Syarat & Ketentuan</span>
                            </a>
                        </li>
                        <li>
                            <a href="index.php" class="hover:text-deepTeal dark:hover:text-white transition-colors flex items-center gap-1.5 sm:gap-2 group text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-deepTeal dark:text-white transition-transform group-hover:translate-x-0.5 shrink-0"></i>
                                <span>Cara Order</span>
                            </a>
                        </li>
                        <li>
                            <button type="button" onclick="openInfoModal('reseller')" class="hover:text-deepTeal dark:hover:text-white transition-colors focus:outline-none flex items-center gap-1.5 sm:gap-2 group text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-deepTeal dark:text-white transition-transform group-hover:translate-x-0.5 shrink-0"></i>
                                <span>Panduan Reseller</span>
                            </button>
                        </li>
                    </ul>
                </div>

                <!-- Kolom 3 Kanan: HUBUNGI KAMI -->
                <div class="col-span-1 md:col-span-3 flex flex-col items-start text-left">
                    <h4 class="text-xs font-extrabold uppercase tracking-widest text-charcoal dark:text-white mb-3 sm:mb-4">
                        HUBUNGI KAMI
                    </h4>
                    <div class="space-y-2.5 text-xs text-gray-600 dark:text-gray-300">
                        <div class="flex items-start gap-2">
                            <i class="fa-solid fa-location-dot text-[#0E9594] dark:text-white text-sm shrink-0 mt-0.5"></i>
                            <span class="font-medium leading-tight">Jawa Barat, Indonesia</span>
                        </div>
                        <?php if($admin_wa_link): ?>
                        <div class="flex items-start gap-2">
                            <i class="fa-brands fa-whatsapp text-[#0E9594] dark:text-white text-sm shrink-0 mt-0.5"></i>
                            <a href="https://wa.me/<?= htmlspecialchars($admin_wa_link) ?>" target="_blank" rel="noopener noreferrer"
                               class="font-medium hover:text-deepTeal dark:hover:text-white transition-colors whitespace-nowrap leading-tight">
                                <?= htmlspecialchars($admin_wa_formatted ?: ('+' . $admin_wa_link)) ?>
                            </a>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

            </div>
        </div>

        <!-- Copyright -->
        <div class="border-t border-gray-100 dark:border-darkSlate-border py-4 text-[11px] text-gray-500 dark:text-[#A1A1AA] font-medium">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-1.5 sm:gap-2 text-left sm:text-center">
                <span>&copy; <?= date('Y') ?> <?= htmlspecialchars($web_name) ?>. All rights reserved.</span>
            </div>
        </div>
    </footer>

    <script>
        function openInfoModal(type) {
            if (type === 'reseller') {
                const modal = document.getElementById('modalPanduanReseller');
                if (modal) {
                    modal.classList.remove('hidden');
                    document.body.style.overflow = 'hidden';
                }
            }
        }

        function closeInfoModal(type) {
            if (type === 'reseller') {
                const modal = document.getElementById('modalPanduanReseller');
                if (modal) {
                    modal.classList.add('hidden');
                    document.body.style.overflow = '';
                }
            }
        }

        const resellerModal = document.getElementById('modalPanduanReseller');
        if (resellerModal) {
            resellerModal.addEventListener('click', function(e) {
                if (e.target === this) {
                    this.classList.add('hidden');
                    document.body.style.overflow = '';
                }
            });
        }
    </script>
</body>
</html>
<?php
    exit;
}

header('Content-Type: application/json');
error_reporting(0);

// ==============================================
// 1. AMBIL SETTING DARI DATABASE
// ==============================================
$q_set = mysqli_query($conn, "SELECT setting_key, setting_value FROM settings");
$settings = [];
while($s = mysqli_fetch_assoc($q_set)) { $settings[$s['setting_key']] = $s['setting_value']; }

$web_name    = ark_setting('web_name', 'ArkPrem');
$markup_val  = (float)ark_setting('markup_reseller', ark_setting('profit_markup', 10));
$markup_type = ark_setting('markup_type_reseller', ark_setting('markup_type', 'percent'));

// ==============================================
// 2. HELPERS
// ==============================================
function normalizeWa($no) {
    $no = preg_replace('/\D+/', '', (string)$no);
    if ($no === '') return '';
    if (substr($no, 0, 1) === '0') $no = '62' . substr($no, 1);
    elseif (substr($no, 0, 1) === '8') $no = '62' . $no;
    return $no;
}

function isValidWa($no) {
    if ($no === '') return false;
    if (!preg_match('/^62\d+$/', $no)) return false;
    return (strlen($no) >= 10 && strlen($no) <= 16);
}

function rupiah($n) { return number_format((int)$n, 0, ',', '.'); }

// ==============================================
// 3. MAIN LOGIC
// ==============================================
$sid = isset($_POST['sid']) ? (int)$_POST['sid'] : 0;
$wa  = isset($_POST['wa'])  ? (string)$_POST['wa'] : '';
$qty = isset($_POST['qty']) ? (int)$_POST['qty'] : 1;
$coupon_code = isset($_POST['coupon_code']) ? strtoupper(mysqli_real_escape_string($conn, trim($_POST['coupon_code']))) : '';

if ($qty < 1 || $qty > 100) {
    echo json_encode(['success' => false, 'message' => 'Jumlah pembelian harus antara 1 sampai 100.']);
    exit;
}
$wa = ark_wa_normalize($wa) ?: normalizeWa($wa);
if (!isValidWa($wa)) { echo json_encode(['success' => false, 'message' => 'Nomor WhatsApp tidak valid. Gunakan format yang benar!']); exit; }

$q_prod = mysqli_query($conn, "SELECT * FROM services WHERE id='$sid' LIMIT 1");
$prod = $q_prod ? mysqli_fetch_assoc($q_prod) : null;
$order_type = $prod ? (($prod['order_type'] ?? 'automatic') === 'manual' ? 'manual' : 'automatic') : 'automatic';

$premku_catalog = function_exists('premku_products') ? premku_products() : null;
$res_api = is_array($premku_catalog)
    ? ['success' => !empty($premku_catalog['products']), 'products' => $premku_catalog['products']]
    : requestAPI('products', []);
$api_price = 0; 
$prod_name = "Produk #".$sid; 
$package_name = '';
$stok_pusat = 0;

if (isset($res_api['success']) && $res_api['success']) {
    foreach ($res_api['products'] as $p) {
        if ($p['id'] == $sid) {
            $api_price = (double)$p['price']; 
            $prod_name = $p['name']; 
            $stok_pusat = (int)$p['stock']; 
            break;
        }
    }
}

if ($order_type === 'manual' || ($prod && $api_price == 0 && ($prod['price_buyer'] ?? 0) > 0)) {
    echo json_encode(['success' => false, 'message' => 'Produk ini termasuk Manual Order. Silakan order lewat WhatsApp Admin dari halaman katalog.']);
    exit;
}

if ($api_price == 0) {
    if (function_exists('ark_log_system')) {
        ark_log_system('Akun Premium - Premku', 'Produk tidak ditemukan pada katalog Premku.', [
            'provider' => 'Premku', 'event' => 'catalog.lookup', 'product' => $prod_name, 'wa' => $wa,
            'extra' => ['service_id' => $sid],
        ]);
    }
    echo json_encode(['success' => false, 'message' => 'Paket ini sedang tidak tersedia. Silakan pilih paket lain.']);
    exit;
}
if ($stok_pusat < $qty) {
    if (function_exists('ark_log_system')) {
        ark_log_system('Akun Premium - Premku', 'Stok Premku tidak mencukupi permintaan.', [
            'provider' => 'Premku', 'event' => 'catalog.stock', 'product' => $prod_name, 'wa' => $wa,
            'extra' => ['diminta' => $qty, 'tersedia' => $stok_pusat],
        ]);
    }
    echo json_encode(['success' => false, 'message' => 'Stok paket ini sedang tidak mencukupi. Silakan pilih jumlah lain atau hubungi admin.']);
    exit;
}

$price_jual = (float)ark_variant_price([
    'price' => $api_price,
    'price_reseller' => $prod['price_reseller'] ?? null,
    'price_buyer' => $prod['price_buyer'] ?? null,
    'price_jual' => $prod['price_jual'] ?? 0,
    'order_type' => 'automatic',
], $role);
$subtotal = $price_jual * $qty;
$discount = 0; 
$final_coupon = null;

if (!empty($coupon_code)) {
    $q_coupon = mysqli_query($conn, "SELECT * FROM coupons WHERE code='$coupon_code' AND status='active' AND expired_at >= CURDATE() AND quota > 0");
    $coupon = mysqli_fetch_assoc($q_coupon);
    if ($coupon && $subtotal >= $coupon['min_order']) {
        $discount = $subtotal * ((float)$coupon['discount_percent'] / 100);
        $maxDisc = (float)($coupon['max_discount'] ?? 0);
        if ($maxDisc > 0 && $discount > $maxDisc) $discount = $maxDisc;
        $final_coupon = $coupon_code;
        ark_log_anomaly('voucher', $coupon_code, 'success', ['reason' => 'Voucher dipakai checkout: diskon Rp ' . number_format($discount, 0, ',', '.')]);
    } else {
        $reasonCode = 'not_found';
        $reasonText = 'Kode voucher tidak ditemukan';
        $qAny = mysqli_query($conn, "SELECT * FROM coupons WHERE code='$coupon_code' LIMIT 1");
        $anyCoupon = $qAny ? mysqli_fetch_assoc($qAny) : null;
        if ($anyCoupon) {
            if ((string)$anyCoupon['status'] !== 'active') { $reasonCode = 'inactive'; $reasonText = 'Voucher tidak aktif'; }
            elseif ((string)$anyCoupon['expired_at'] < date('Y-m-d')) { $reasonCode = 'expired'; $reasonText = 'Voucher kedaluwarsa'; }
            elseif ((int)$anyCoupon['quota'] <= 0) { $reasonCode = 'quota_exceeded'; $reasonText = 'Kuota voucher habis'; }
            elseif ($subtotal < (float)$anyCoupon['min_order']) { $reasonCode = 'min_order_not_met'; $reasonText = 'Minimal belanja Rp ' . number_format((float)$anyCoupon['min_order'], 0, ',', '.') . ' belum terpenuhi (subtotal Rp ' . number_format($subtotal, 0, ',', '.') . ')'; }
            else { $reasonCode = 'invalid'; $reasonText = 'Voucher tidak valid'; }
        }
        ark_log_anomaly('voucher', $coupon_code, $reasonCode, ['reason' => $reasonText]);
    }
}

$total_pay = max(1, (int)round($subtotal - $discount));

$coupon_claimed = false;
if ($final_coupon !== null) {
    mysqli_query($conn, "UPDATE coupons SET quota = quota - 1 WHERE code='$final_coupon' AND quota > 0");
    if (mysqli_affected_rows($conn) !== 1) {
        ark_log_anomaly('voucher', (string)$coupon_code, 'quota_exceeded', ['reason' => 'Kuota kupon habis saat diklaim']);
        echo json_encode(['success' => false, 'message' => 'Kuota kupon baru saja habis. Silakan hapus kode kupon atau coba lagi.']);
        exit;
    }
    $coupon_claimed = true;
}

$call_premku_pay = static function ($amount) {
    if (function_exists('premku_api')) {
        $r = premku_api('pay', ['amount' => (int)$amount]);
        $d = is_array($r['data']) ? $r['data'] : [];
        if ($r['ok']) {
            return [
                'ok' => isset($d['success']) ? (bool)$d['success'] : !empty($d['data']['invoice']),
                'data' => $d['data'] ?? [],
                'message' => (string)($d['message'] ?? ($d['msg'] ?? '')),
                'http' => (int)$r['http'],
                'raw' => (string)$r['raw'],
            ];
        }
        return [
            'ok' => false,
            'data' => $d['data'] ?? [],
            'message' => (string)($r['error'] !== '' ? $r['error'] : ($d['message'] ?? 'Balasan Premku tidak valid.')),
            'http' => (int)$r['http'],
            'raw' => (string)$r['raw'],
        ];
    }
    $r = requestAPI('pay', ['amount' => (int)$amount]);
    return [
        'ok' => is_array($r) && !empty($r['success']),
        'data' => is_array($r) ? ($r['data'] ?? []) : [],
        'message' => is_array($r) ? (string)($r['message'] ?? json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) : 'Balasan tidak valid.',
        'http' => 0,
        'raw' => is_array($r) ? (string)json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '',
    ];
};

$pay_res = $call_premku_pay($total_pay);
$used_amount = $total_pay;

if (!$pay_res['ok']) {
    $err_text = $pay_res['message'] . ' ' . $pay_res['raw'];
    $is_pending_dup = (bool)preg_match('/pending|tagihan|nominal|duplikat|duplicate|sudah\s*ada|already\s*exist|active\s*invoice|masih\s*aktif/i', $err_text);

    if ($is_pending_dup) {
        $retry_amount = $total_pay + random_int(1, 5);
        if (function_exists('ark_log_system')) {
            ark_log_system('Akun Premium - Premku', 'Tagihan pending nominal sama ditolak Premku, retry dengan nominal unik: ' . $pay_res['message'], [
                'provider' => 'Premku', 'event' => 'pay.pending_retry', 'product' => $prod_name, 'wa' => $wa,
                'http' => $pay_res['http'],
                'extra' => ['amount_awal' => $total_pay, 'amount_retry' => $retry_amount, 'raw' => $pay_res['raw']],
            ], 'warning');
        }
        $pay_res = $call_premku_pay($retry_amount);
        if ($pay_res['ok']) {
            $used_amount = $retry_amount;
        }
    }
}

if (!$pay_res['ok']) {
    if ($coupon_claimed) {
        mysqli_query($conn, "UPDATE coupons SET quota = quota + 1 WHERE code='$final_coupon'");
    }
    if (function_exists('ark_log_system')) {
        ark_log_system('Akun Premium - Premku', $pay_res['message'] !== '' ? $pay_res['message'] : 'Gagal membuat tagihan Premku.', [
            'provider' => 'Premku', 'event' => 'pay.create', 'product' => $prod_name, 'wa' => $wa,
            'http' => $pay_res['http'],
            'extra' => ['amount' => $used_amount, 'raw' => $pay_res['raw']],
        ]);
    }
    echo json_encode(['success' => false, 'message' => function_exists('ark_user_error_message') ? ark_user_error_message() : 'Pesanan gagal dibuat karena kendala sistem sementara. Silakan coba beberapa saat lagi atau segera hubungi admin.']);
    exit;
}

$inv_depo = mysqli_real_escape_string($conn, (string)($pay_res['data']['invoice'] ?? ''));
$total_final = (int)($pay_res['data']['total_bayar'] ?? $used_amount);

$trx_local = 'TRX-' . strtoupper(base_convert((string) time(), 10, 36))
    . strtoupper(str_pad(base_convert((string) random_int(0, 2176782335), 10, 36), 6, '0', STR_PAD_LEFT));
$wa_esc = mysqli_real_escape_string($conn, $wa);
$coupon_esc = $final_coupon ? "'$final_coupon'" : "NULL";
$reseller_sql = $reseller_id > 0 ? (string)$reseller_id : "NULL";
$prod_name_esc = mysqli_real_escape_string($conn, $prod_name);
$package_esc = mysqli_real_escape_string($conn, $package_name);
$role_esc = mysqli_real_escape_string($conn, $role);

$sql = "INSERT INTO transactions (trx_local, inv_deposit, service_id, qty, target_wa, amount_pay, coupon_used, reseller_id, status, product_name, package_name, role_type, order_kind)
        VALUES ('$trx_local', '$inv_depo', '$sid', '$qty', '$wa_esc', '$total_final', $coupon_esc, $reseller_sql, 'WAITING', '$prod_name_esc', '$package_esc', '$role_esc', '$order_type')";

$dbErr = '';
try {
    $saved = mysqli_query($conn, $sql);
} catch (Throwable $e) {
    $saved = false;
    $dbErr = $e->getMessage();
}
if ($saved) {
    echo json_encode(['success' => true, 'trx' => $trx_local]);
} else {
    if ($coupon_claimed) {
        mysqli_query($conn, "UPDATE coupons SET quota = quota + 1 WHERE code='$final_coupon'");
    }
    if (function_exists('ark_log_system')) {
        ark_log_system('Akun Premium - Premku', $dbErr !== '' ? $dbErr : 'Gagal menyimpan transaksi ke database.', [
            'provider' => 'Lokal', 'event' => 'db.insert', 'product' => $prod_name, 'wa' => $wa,
            'extra' => ['trx' => $trx_local],
        ]);
    }
    echo json_encode(['success' => false, 'message' => function_exists('ark_user_error_message') ? ark_user_error_message() : 'Pesanan gagal dibuat karena kendala sistem sementara. Silakan coba beberapa saat lagi atau segera hubungi admin.']);
}
