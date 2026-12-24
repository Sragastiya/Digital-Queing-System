<?php

namespace App\Services;

use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Self-contained ISO/IEC 18004 QR Code (Byte mode, ECC Level M, Versions 1-10)
 * SVG generator and strict registration-URL validator.
 *
 * Runs purely in PHP with zero external libraries, OS binaries, or network calls.
 */
class QrCodeService
{
    /**
     * ECC Level M table for Versions 1..10 (ISO/IEC 18004 Table 9):
     * [totalDataCodewords, ecCodewordsPerBlock, group1Blocks, group1DataCW, group2Blocks, group2DataCW]
     */
    private const VERSION_TABLE_M = [
        1 => [16, 10, 1, 16, 0, 0],
        2 => [28, 16, 1, 28, 0, 0],
        3 => [44, 26, 1, 44, 0, 0],
        4 => [64, 18, 2, 32, 0, 0],
        5 => [86, 24, 2, 43, 0, 0],
        6 => [108, 16, 4, 27, 0, 0],
        7 => [124, 18, 4, 31, 0, 0],
        8 => [154, 22, 2, 38, 2, 39],
        9 => [182, 22, 3, 36, 2, 37],
        10 => [216, 26, 4, 43, 1, 44],
    ];

    /**
     * Alignment pattern center coordinates (ISO/IEC 18004 Table E.1).
     */
    private const ALIGNMENT_CENTERS = [
        1 => [],
        2 => [6, 18],
        3 => [6, 22],
        4 => [6, 26],
        5 => [6, 30],
        6 => [6, 34],
        7 => [6, 22, 38],
        8 => [6, 24, 42],
        9 => [6, 26, 46],
        10 => [6, 28, 50],
    ];

    /** @var array<int, int> */
    private array $gfExp = [];

    /** @var array<int, int> */
    private array $gfLog = [];

    public function __construct()
    {
        $this->initGaloisField();
    }

    public function defaultOriginUrl(Request $request): string
    {
        try {
            return $this->normalizeRegistrationUrl($request->getSchemeAndHttpHost().'/');
        } catch (InvalidArgumentException) {
            $configured = config('app.url');
            if (is_string($configured) && trim($configured) !== '') {
                try {
                    return $this->normalizeRegistrationUrl($configured);
                } catch (InvalidArgumentException) {
                    // Fall through to safe local default.
                }
            }

            return 'http://localhost/';
        }
    }

    /**
     * Validate and normalize a customer registration root URL.
     *
     * Only http:// or https:// origins pointing strictly to the root path ("/")
     * with no credentials, subpaths, query strings, or fragments are accepted.
     *
     * @throws InvalidArgumentException
     */
    public function normalizeRegistrationUrl(string $rawUrl): string
    {
        $trimmed = trim($rawUrl);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Masukkan alamat pendaftaran yang valid.');
        }

        if (strlen($trimmed) > 180) {
            throw new InvalidArgumentException('Alamat pendaftaran terlalu panjang (maksimal 180 karakter).');
        }

        if (preg_match('/[\x00-\x20\x7f]/', $trimmed) === 1) {
            throw new InvalidArgumentException('Alamat pendaftaran tidak boleh mengandung spasi atau karakter kontrol.');
        }

        $parts = parse_url($trimmed);
        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw new InvalidArgumentException('Gunakan alamat lengkap diawali http:// atau https://, misalnya http://192.168.1.10:8085/.');
        }

        $scheme = strtolower($parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('Skema alamat harus http:// atau https://.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('Alamat pendaftaran tidak boleh memuat kredensial pengguna.');
        }

        $path = $parts['path'] ?? '';
        if ($path !== '' && $path !== '/') {
            throw new InvalidArgumentException('Kode QR hanya boleh mengarah ke halaman utama pendaftaran (/), bukan tautan tiket atau halaman staf.');
        }

        if (isset($parts['query']) || isset($parts['fragment']) || str_contains($trimmed, '?') || str_contains($trimmed, '#')) {
            throw new InvalidArgumentException('Alamat pendaftaran tidak boleh memuat parameter query atau fragment.');
        }

        $host = strtolower($parts['host']);
        if (! $this->isValidHost($host)) {
            throw new InvalidArgumentException('Nama host atau alamat IP tidak valid.');
        }

        $portSuffix = '';
        if (isset($parts['port'])) {
            $port = (int) $parts['port'];
            if ($port < 1 || $port > 65535) {
                throw new InvalidArgumentException('Nomor port harus antara 1 dan 65535.');
            }
            $isDefaultPort = ($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443);
            if (! $isDefaultPort) {
                $portSuffix = ':'.$port;
            }
        }

        return $scheme.'://'.$host.$portSuffix.'/';
    }

    public function isLocalhostUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $trimmedHost = trim($host, '[]');

        if ($trimmedHost === 'localhost' || str_ends_with($trimmedHost, '.localhost')) {
            return true;
        }

        $packed = @inet_pton($trimmedHost);
        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 4) {
            // 127.0.0.0/8 loopback or 0.0.0.0 unspecified
            return ord($packed[0]) === 127 || $packed === "\x00\x00\x00\x00";
        }

        // IPv6 loopback (::1), unspecified (::), or IPv4-mapped loopback/unspecified (::ffff:127.x.x.x / ::ffff:0.0.0.0)
        if ($packed === str_repeat("\x00", 15)."\x01" || $packed === str_repeat("\x00", 16)) {
            return true;
        }

        if (str_starts_with($packed, str_repeat("\x00", 10)."\xff\xff")) {
            $v4 = substr($packed, 12, 4);

            return ord($v4[0]) === 127 || $v4 === "\x00\x00\x00\x00";
        }

        return false;
    }

    /**
     * Render a crisp, scalable SVG QR code for the given payload.
     */
    public function toSvg(
        string $payload,
        int $quietZone = 4,
        string $darkColor = '#0f172a',
        string $lightColor = '#ffffff',
        string $ariaLabel = 'Kode QR pendaftaran antrean',
    ): string {
        $matrix = $this->encodeMatrix($payload);
        $size = count($matrix);
        $margin = max(4, $quietZone);
        $viewSize = $size + ($margin * 2);

        $pathParts = [];
        for ($r = 0; $r < $size; $r++) {
            $c = 0;
            while ($c < $size) {
                if (! $matrix[$r][$c]) {
                    $c++;
                    continue;
                }
                $start = $c;
                while ($c < $size && $matrix[$r][$c]) {
                    $c++;
                }
                $run = $c - $start;
                $x = $start + $margin;
                $y = $r + $margin;
                $pathParts[] = "M{$x} {$y}h{$run}v1h-{$run}z";
            }
        }

        $escapedLabel = htmlspecialchars($ariaLabel, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $escapedLight = htmlspecialchars($lightColor, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $escapedDark = htmlspecialchars($darkColor, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $pathData = implode('', $pathParts);

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$viewSize.' '.$viewSize.'"'
            .' shape-rendering="crispEdges" role="img" aria-label="'.$escapedLabel.'">'
            .'<rect width="'.$viewSize.'" height="'.$viewSize.'" fill="'.$escapedLight.'"/>'
            .'<path d="'.$pathData.'" fill="'.$escapedDark.'"/>'
            .'</svg>';
    }

    /**
     * Encode UTF-8 string into a boolean 2D QR module matrix (true = dark, false = light).
     *
     * @return array<int, array<int, bool>>
     */
    public function encodeMatrix(string $payload): array
    {
        $bytes = array_values(unpack('C*', $payload) ?: []);
        $byteLength = count($bytes);
        if ($byteLength === 0) {
            throw new InvalidArgumentException('Data QR tidak boleh kosong.');
        }

        $version = $this->selectVersion($byteLength);
        $size = ($version * 4) + 17;

        $codewords = $this->buildFinalCodewords($bytes, $version);

        $modules = array_fill(0, $size, array_fill(0, $size, false));
        $isFunction = array_fill(0, $size, array_fill(0, $size, false));

        $this->drawFunctionPatterns($modules, $isFunction, $version);
        $this->drawCodewords($modules, $isFunction, $codewords);

        $bestPenalty = PHP_INT_MAX;
        $bestMatrix = $modules;

        for ($mask = 0; $mask < 8; $mask++) {
            $candidate = $this->applyMask($modules, $isFunction, $mask);
            $this->drawFormatBits($candidate, $mask);
            $penalty = $this->computePenaltyScore($candidate);
            if ($penalty < $bestPenalty) {
                $bestPenalty = $penalty;
                $bestMatrix = $candidate;
            }
        }

        return $bestMatrix;
    }

    private function isValidHost(string $host): bool
    {
        if ($host === '' || str_ends_with($host, '.')) {
            return false;
        }

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return true;
        }

        // Reject all-numeric / shorthand numeric hosts (e.g., 12345 or 0177.0.0.1) that are not valid IPv4.
        if (preg_match('/^[0-9.]+$/', $host) === 1) {
            return false;
        }

        return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    private function selectVersion(int $byteLength): int
    {
        foreach (self::VERSION_TABLE_M as $version => $spec) {
            $totalDataBits = $spec[0] * 8;
            $countBits = $version <= 9 ? 8 : 16;
            $requiredBits = 4 + $countBits + ($byteLength * 8);
            if ($requiredBits <= $totalDataBits) {
                return $version;
            }
        }

        throw new InvalidArgumentException('Data QR melebihi kapasitas maksimum (213 byte).');
    }

    /**
     * @param  array<int, int>  $bytes
     * @return array<int, int>
     */
    private function buildFinalCodewords(array $bytes, int $version): array
    {
        [$totalDataCw, $ecPerBlock, $g1Blocks, $g1DataCw, $g2Blocks, $g2DataCw] = self::VERSION_TABLE_M[$version];

        $bits = [];
        // Byte mode indicator: 0100
        $this->appendBits($bits, 0b0100, 4);
        // Character count indicator
        $this->appendBits($bits, count($bytes), $version <= 9 ? 8 : 16);
        // Payload bytes
        foreach ($bytes as $byte) {
            $this->appendBits($bits, $byte, 8);
        }

        $capacityBits = $totalDataCw * 8;
        // Terminator (up to 4 zero bits)
        $terminatorLen = min(4, $capacityBits - count($bits));
        $this->appendBits($bits, 0, $terminatorLen);

        // Pad to byte boundary
        $padToByte = (8 - (count($bits) % 8)) % 8;
        $this->appendBits($bits, 0, $padToByte);

        $dataCodewords = [];
        for ($i = 0; $i < count($bits); $i += 8) {
            $byte = 0;
            for ($b = 0; $b < 8; $b++) {
                $byte = ($byte << 1) | $bits[$i + $b];
            }
            $dataCodewords[] = $byte;
        }

        // Pad codewords 0xEC, 0x11 alternately
        $padBytes = [0xEC, 0x11];
        $padIndex = 0;
        while (count($dataCodewords) < $totalDataCw) {
            $dataCodewords[] = $padBytes[$padIndex % 2];
            $padIndex++;
        }

        // Split into Reed-Solomon blocks and compute ECC
        $dataBlocks = [];
        $ecBlocks = [];
        $offset = 0;
        $generator = $this->rsGeneratorPoly($ecPerBlock);

        for ($i = 0; $i < $g1Blocks; $i++) {
            $block = array_slice($dataCodewords, $offset, $g1DataCw);
            $offset += $g1DataCw;
            $dataBlocks[] = $block;
            $ecBlocks[] = $this->rsComputeRemainder($block, $generator);
        }
        for ($i = 0; $i < $g2Blocks; $i++) {
            $block = array_slice($dataCodewords, $offset, $g2DataCw);
            $offset += $g2DataCw;
            $dataBlocks[] = $block;
            $ecBlocks[] = $this->rsComputeRemainder($block, $generator);
        }

        // Interleave data codewords, then ECC codewords
        $result = [];
        $maxDataLen = max($g1DataCw, $g2DataCw);
        for ($i = 0; $i < $maxDataLen; $i++) {
            foreach ($dataBlocks as $block) {
                if (isset($block[$i])) {
                    $result[] = $block[$i];
                }
            }
        }
        for ($i = 0; $i < $ecPerBlock; $i++) {
            foreach ($ecBlocks as $block) {
                $result[] = $block[$i];
            }
        }

        return $result;
    }

    /**
     * @param  array<int, int>  $bits
     */
    private function appendBits(array &$bits, int $value, int $length): void
    {
        for ($i = $length - 1; $i >= 0; $i--) {
            $bits[] = ($value >> $i) & 1;
        }
    }

    /**
     * @param  array<int, array<int, bool>>  $modules
     * @param  array<int, array<int, bool>>  $isFunction
     */
    private function drawFunctionPatterns(array &$modules, array &$isFunction, int $version): void
    {
        $size = count($modules);

        // Timing patterns (row 6 and col 6)
        for ($i = 0; $i < $size; $i++) {
            $dark = ($i % 2) === 0;
            $this->setFunctionModule($modules, $isFunction, 6, $i, $dark);
            $this->setFunctionModule($modules, $isFunction, $i, 6, $dark);
        }

        // Finder patterns + 1-module white separators
        $this->drawFinderPattern($modules, $isFunction, 3, 3);
        $this->drawFinderPattern($modules, $isFunction, 3, $size - 4);
        $this->drawFinderPattern($modules, $isFunction, $size - 4, 3);

        // Alignment patterns
        $centers = self::ALIGNMENT_CENTERS[$version];
        $centerCount = count($centers);
        for ($i = 0; $i < $centerCount; $i++) {
            for ($j = 0; $j < $centerCount; $j++) {
                // Skip corners occupied by finder patterns
                if (($i === 0 && $j === 0)
                    || ($i === 0 && $j === $centerCount - 1)
                    || ($i === $centerCount - 1 && $j === 0)) {
                    continue;
                }
                $this->drawAlignmentPattern($modules, $isFunction, $centers[$i], $centers[$j]);
            }
        }

        // Reserve format information areas (values written per mask later)
        for ($i = 0; $i <= 5; $i++) {
            $this->setFunctionModule($modules, $isFunction, 8, $i, false);
            $this->setFunctionModule($modules, $isFunction, $i, 8, false);
        }
        $this->setFunctionModule($modules, $isFunction, 8, 7, false);
        $this->setFunctionModule($modules, $isFunction, 8, 8, false);
        $this->setFunctionModule($modules, $isFunction, 7, 8, false);
        for ($i = 0; $i < 8; $i++) {
            $this->setFunctionModule($modules, $isFunction, 8, $size - 1 - $i, false);
        }
        for ($i = 0; $i < 7; $i++) {
            $this->setFunctionModule($modules, $isFunction, $size - 1 - $i, 8, false);
        }
        // Always-dark module at (size - 8, 8)
        $this->setFunctionModule($modules, $isFunction, $size - 8, 8, true);

        // Version information (Versions 7+)
        if ($version >= 7) {
            $this->drawVersionBits($modules, $isFunction, $version);
        }
    }

    /**
     * @param  array<int, array<int, bool>>  $modules
     * @param  array<int, array<int, bool>>  $isFunction
     */
    private function drawFinderPattern(array &$modules, array &$isFunction, int $centerRow, int $centerCol): void
    {
        $size = count($modules);
        for ($dr = -4; $dr <= 4; $dr++) {
            for ($dc = -4; $dc <= 4; $dc++) {
                $r = $centerRow + $dr;
                $c = $centerCol + $dc;
                if ($r < 0 || $r >= $size || $c < 0 || $c >= $size) {
                    continue;
                }
                $dist = max(abs($dr), abs($dc));
                $dark = $dist !== 2 && $dist !== 4;
                $this->setFunctionModule($modules, $isFunction, $r, $c, $dark);
            }
        }
    }

    /**
     * @param  array<int, array<int, bool>>  $modules
     * @param  array<int, array<int, bool>>  $isFunction
     */
    private function drawAlignmentPattern(array &$modules, array &$isFunction, int $centerRow, int $centerCol): void
    {
        for ($dr = -2; $dr <= 2; $dr++) {
            for ($dc = -2; $dc <= 2; $dc++) {
                $dark = max(abs($dr), abs($dc)) !== 1;
                $this->setFunctionModule($modules, $isFunction, $centerRow + $dr, $centerCol + $dc, $dark);
            }
        }
    }

    /**
     * @param  array<int, array<int, bool>>  $modules
     * @param  array<int, array<int, bool>>  $isFunction
     */
    private function drawVersionBits(array &$modules, array &$isFunction, int $version): void
    {
        $size = count($modules);
        $rem = $version;
        for ($i = 0; $i < 12; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
        }
        $bits = ($version << 12) | $rem;

        for ($i = 0; $i < 18; $i++) {
            $dark = (($bits >> $i) & 1) !== 0;
            $a = $size - 11 + ($i % 3);
            $b = intdiv($i, 3);
            $this->setFunctionModule($modules, $isFunction, $a, $b, $dark);
            $this->setFunctionModule($modules, $isFunction, $b, $a, $dark);
        }
    }

    /**
     * @param  array<int, array<int, bool>>  $modules
     */
    private function drawFormatBits(array &$modules, int $mask): void
    {
        $size = count($modules);
        // ECC Level M format indicator bits = 00
        $data = (0b00 << 3) | $mask;
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;

        // First copy around top-left finder
        for ($i = 0; $i <= 5; $i++) {
            $modules[$i][8] = (($bits >> $i) & 1) !== 0;
        }
        $modules[7][8] = (($bits >> 6) & 1) !== 0;
        $modules[8][8] = (($bits >> 7) & 1) !== 0;
        $modules[8][7] = (($bits >> 8) & 1) !== 0;
        for ($i = 9; $i < 15; $i++) {
            $modules[8][14 - $i] = (($bits >> $i) & 1) !== 0;
        }

        // Second copy split between top-right and bottom-left finders
        for ($i = 0; $i < 8; $i++) {
            $modules[8][$size - 1 - $i] = (($bits >> $i) & 1) !== 0;
        }
        for ($i = 8; $i < 15; $i++) {
            $modules[$size - 15 + $i][8] = (($bits >> $i) & 1) !== 0;
        }
        $modules[$size - 8][8] = true;
    }

    /**
     * @param  array<int, array<int, bool>>  $modules
     * @param  array<int, array<int, bool>>  $isFunction
     * @param  array<int, int>  $codewords
     */
    private function drawCodewords(array &$modules, array $isFunction, array $codewords): void
    {
        $size = count($modules);
        $bitIndex = 0;
        $totalBits = count($codewords) * 8;

        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            $upward = ((($right + 1) & 2) === 0);
            for ($vert = 0; $vert < $size; $vert++) {
                $row = $upward ? ($size - 1 - $vert) : $vert;
                for ($j = 0; $j < 2; $j++) {
                    $col = $right - $j;
                    if (! $isFunction[$row][$col]) {
                        $dark = false;
                        if ($bitIndex < $totalBits) {
                            $byte = $codewords[$bitIndex >> 3];
                            $dark = (($byte >> (7 - ($bitIndex & 7))) & 1) !== 0;
                        }
                        $modules[$row][$col] = $dark;
                        $bitIndex++;
                    }
                }
            }
        }
    }

    /**
     * @param  array<int, array<int, bool>>  $modules
     * @param  array<int, array<int, bool>>  $isFunction
     * @return array<int, array<int, bool>>
     */
    private function applyMask(array $modules, array $isFunction, int $mask): array
    {
        $size = count($modules);
        $masked = $modules;

        for ($r = 0; $r < $size; $r++) {
            for ($c = 0; $c < $size; $c++) {
                if ($isFunction[$r][$c]) {
                    continue;
                }
                $invert = match ($mask) {
                    0 => (($r + $c) % 2) === 0,
                    1 => ($r % 2) === 0,
                    2 => ($c % 3) === 0,
                    3 => (($r + $c) % 3) === 0,
                    4 => ((intdiv($r, 2) + intdiv($c, 3)) % 2) === 0,
                    5 => (($r * $c) % 2 + ($r * $c) % 3) === 0,
                    6 => (((($r * $c) % 2) + (($r * $c) % 3)) % 2) === 0,
                    7 => (((($r + $c) % 2) + (($r * $c) % 3)) % 2) === 0,
                };
                if ($invert) {
                    $masked[$r][$c] = ! $masked[$r][$c];
                }
            }
        }

        return $masked;
    }

    /**
     * Standard ISO/IEC 18004 4-rule penalty score for mask selection.
     *
     * @param  array<int, array<int, bool>>  $matrix
     */
    private function computePenaltyScore(array $matrix): int
    {
        $size = count($matrix);
        $score = 0;

        // Rule 1: adjacent modules in row/column with same color (>= 5)
        for ($r = 0; $r < $size; $r++) {
            $runColor = $matrix[$r][0];
            $runLen = 1;
            for ($c = 1; $c < $size; $c++) {
                if ($matrix[$r][$c] === $runColor) {
                    $runLen++;
                } else {
                    if ($runLen >= 5) {
                        $score += 3 + ($runLen - 5);
                    }
                    $runColor = $matrix[$r][$c];
                    $runLen = 1;
                }
            }
            if ($runLen >= 5) {
                $score += 3 + ($runLen - 5);
            }
        }

        for ($c = 0; $c < $size; $c++) {
            $runColor = $matrix[0][$c];
            $runLen = 1;
            for ($r = 1; $r < $size; $r++) {
                if ($matrix[$r][$c] === $runColor) {
                    $runLen++;
                } else {
                    if ($runLen >= 5) {
                        $score += 3 + ($runLen - 5);
                    }
                    $runColor = $matrix[$r][$c];
                    $runLen = 1;
                }
            }
            if ($runLen >= 5) {
                $score += 3 + ($runLen - 5);
            }
        }

        // Rule 2: 2x2 blocks of same color
        for ($r = 0; $r < $size - 1; $r++) {
            for ($c = 0; $c < $size - 1; $c++) {
                $color = $matrix[$r][$c];
                if ($color === $matrix[$r][$c + 1]
                    && $color === $matrix[$r + 1][$c]
                    && $color === $matrix[$r + 1][$c + 1]) {
                    $score += 3;
                }
            }
        }

        // Rule 3: finder-like 1:1:3:1:1 patterns with 4 light modules on either side
        $patternA = [true, false, true, true, true, false, true, false, false, false, false];
        $patternB = [false, false, false, false, true, false, true, true, true, false, true];
        for ($r = 0; $r < $size; $r++) {
            for ($c = 0; $c <= $size - 11; $c++) {
                $matchA = true;
                $matchB = true;
                for ($k = 0; $k < 11; $k++) {
                    $v = $matrix[$r][$c + $k];
                    if ($v !== $patternA[$k]) {
                        $matchA = false;
                    }
                    if ($v !== $patternB[$k]) {
                        $matchB = false;
                    }
                }
                if ($matchA || $matchB) {
                    $score += 40;
                }
            }
        }
        for ($c = 0; $c < $size; $c++) {
            for ($r = 0; $r <= $size - 11; $r++) {
                $matchA = true;
                $matchB = true;
                for ($k = 0; $k < 11; $k++) {
                    $v = $matrix[$r + $k][$c];
                    if ($v !== $patternA[$k]) {
                        $matchA = false;
                    }
                    if ($v !== $patternB[$k]) {
                        $matchB = false;
                    }
                }
                if ($matchA || $matchB) {
                    $score += 40;
                }
            }
        }

        // Rule 4: balance of dark and light modules
        $darkCount = 0;
        for ($r = 0; $r < $size; $r++) {
            for ($c = 0; $c < $size; $c++) {
                if ($matrix[$r][$c]) {
                    $darkCount++;
                }
            }
        }
        $total = $size * $size;
        $k = (int) floor(abs(($darkCount * 20) - ($total * 10)) / $total);
        $score += $k * 10;

        return $score;
    }

    /**
     * @param  array<int, array<int, bool>>  $modules
     * @param  array<int, array<int, bool>>  $isFunction
     */
    private function setFunctionModule(array &$modules, array &$isFunction, int $row, int $col, bool $dark): void
    {
        $modules[$row][$col] = $dark;
        $isFunction[$row][$col] = true;
    }

    private function initGaloisField(): void
    {
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            $this->gfExp[$i] = $x;
            $this->gfLog[$x] = $i;
            $x <<= 1;
            if (($x & 0x100) !== 0) {
                $x ^= 0x11D;
            }
        }
        for ($i = 255; $i < 512; $i++) {
            $this->gfExp[$i] = $this->gfExp[$i - 255];
        }
    }

    private function gfMul(int $a, int $b): int
    {
        if ($a === 0 || $b === 0) {
            return 0;
        }

        return $this->gfExp[$this->gfLog[$a] + $this->gfLog[$b]];
    }

    /**
     * Build Reed-Solomon generator polynomial of degree $degree (excluding leading 1).
     *
     * @return array<int, int>
     */
    private function rsGeneratorPoly(int $degree): array
    {
        $poly = [1];
        for ($i = 0; $i < $degree; $i++) {
            $next = array_fill(0, count($poly) + 1, 0);
            $factor = $this->gfExp[$i];
            for ($j = 0; $j < count($poly); $j++) {
                $next[$j] ^= $poly[$j];
                $next[$j + 1] ^= $this->gfMul($poly[$j], $factor);
            }
            $poly = $next;
        }

        // Drop leading 1 so $poly has exact length $degree
        return array_slice($poly, 1);
    }

    /**
     * @param  array<int, int>  $data
     * @param  array<int, int>  $generator
     * @return array<int, int>
     */
    private function rsComputeRemainder(array $data, array $generator): array
    {
        $degree = count($generator);
        $remainder = array_fill(0, $degree, 0);

        foreach ($data as $byte) {
            $factor = $byte ^ array_shift($remainder);
            $remainder[] = 0;
            if ($factor !== 0) {
                for ($i = 0; $i < $degree; $i++) {
                    $remainder[$i] ^= $this->gfMul($generator[$i], $factor);
                }
            }
        }

        return $remainder;
    }
}
