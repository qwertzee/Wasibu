<?php

function action03PdfEscapeText(string $text): string
{
    $converted = iconv('UTF-8', 'Windows-1252//TRANSLIT', $text);
    if ($converted === false) {
        throw new RuntimeException('Teks nota tidak dapat dikonversi ke encoding PDF.');
    }
    $converted = preg_replace('/[\x00-\x1F]/', ' ', $converted);
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $converted);
}

function action03PdfImageFromPng(string $path): array
{
    if (function_exists('imagecreatefrompng') && function_exists('imagejpeg')) {
        $source = imagecreatefrompng($path);
        if ($source === false) {
            throw new RuntimeException('Logo WASIBU tidak dapat dibaca untuk nota PDF.');
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $canvas = imagecreatetruecolor($width, $height);
        if ($canvas === false) {
            imagedestroy($source);
            throw new RuntimeException('Logo WASIBU gagal disiapkan untuk nota PDF.');
        }
        imagealphablending($canvas, true);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefill($canvas, 0, 0, $white);
        imagecopy($canvas, $source, 0, 0, 0, 0, $width, $height);
        ob_start();
        $encoded = imagejpeg($canvas, null, 90);
        $jpeg = ob_get_clean();
        imagedestroy($source);
        imagedestroy($canvas);
        if (!$encoded || !is_string($jpeg) || $jpeg === '') {
            throw new RuntimeException('Logo WASIBU gagal disiapkan untuk nota PDF.');
        }

        return [
            'width' => $width,
            'height' => $height,
            'rgb' => $jpeg,
            'alpha' => '',
            'format' => 'jpeg',
        ];
    }

    $png = file_get_contents($path);
    if ($png === false || substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") {
        throw new RuntimeException('Logo WASIBU tidak dapat dibaca untuk nota PDF.');
    }

    $offset = 8;
    $width = 0;
    $height = 0;
    $colorType = -1;
    $bitDepth = 0;
    $interlace = -1;
    $compressed = '';
    $length = strlen($png);
    while ($offset + 12 <= $length) {
        $chunkLength = unpack('N', substr($png, $offset, 4))[1];
        $type = substr($png, $offset + 4, 4);
        $data = substr($png, $offset + 8, $chunkLength);
        if ($type === 'IHDR') {
            $header = unpack('Nwidth/Nheight/CbitDepth/CcolorType/Ccompression/Cfilter/Cinterlace', $data);
            $width = (int) $header['width'];
            $height = (int) $header['height'];
            $bitDepth = (int) $header['bitDepth'];
            $colorType = (int) $header['colorType'];
            $interlace = (int) $header['interlace'];
        } elseif ($type === 'IDAT') {
            $compressed .= $data;
        } elseif ($type === 'IEND') {
            break;
        }
        $offset += 12 + $chunkLength;
    }

    if ($width < 1 || $height < 1 || $width > 4096 || $height > 4096 || $bitDepth !== 8 || $colorType !== 6 || $interlace !== 0) {
        throw new RuntimeException('Format logo PNG belum didukung untuk nota PDF.');
    }

    $scanlines = gzuncompress($compressed);
    $stride = $width * 4;
    if ($scanlines === false || strlen($scanlines) !== ($stride + 1) * $height) {
        throw new RuntimeException('Data piksel logo PNG tidak valid.');
    }

    $rgb = '';
    $alpha = '';
    $previous = str_repeat("\0", $stride);
    $readOffset = 0;
    for ($rowIndex = 0; $rowIndex < $height; $rowIndex++) {
        $filter = ord($scanlines[$readOffset++]);
        $rawRow = substr($scanlines, $readOffset, $stride);
        $readOffset += $stride;
        $row = '';
        for ($i = 0; $i < $stride; $i++) {
            $rawByte = ord($rawRow[$i]);
            $left = $i >= 4 ? ord($row[$i - 4]) : 0;
            $up = ord($previous[$i]);
            $upLeft = $i >= 4 ? ord($previous[$i - 4]) : 0;
            if ($filter === 1) {
                $predictor = $left;
            } elseif ($filter === 2) {
                $predictor = $up;
            } elseif ($filter === 3) {
                $predictor = intdiv($left + $up, 2);
            } elseif ($filter === 4) {
                $base = $left + $up - $upLeft;
                $leftDistance = abs($base - $left);
                $upDistance = abs($base - $up);
                $upLeftDistance = abs($base - $upLeft);
                $predictor = $leftDistance <= $upDistance && $leftDistance <= $upLeftDistance
                    ? $left
                    : ($upDistance <= $upLeftDistance ? $up : $upLeft);
            } elseif ($filter === 0) {
                $predictor = 0;
            } else {
                throw new RuntimeException('Filter logo PNG tidak didukung.');
            }
            $row .= chr(($rawByte + $predictor) & 255);
        }

        for ($pixel = 0; $pixel < $stride; $pixel += 4) {
            $rgb .= $row[$pixel] . $row[$pixel + 1] . $row[$pixel + 2];
            $alpha .= $row[$pixel + 3];
        }
        $previous = $row;
    }

    $rgbCompressed = gzcompress($rgb, 6);
    $alphaCompressed = gzcompress($alpha, 6);
    if ($rgbCompressed === false || $alphaCompressed === false) {
        throw new RuntimeException('Piksel logo WASIBU gagal disiapkan untuk PDF.');
    }

    return [
        'width' => $width,
        'height' => $height,
        'rgb' => $rgbCompressed,
        'alpha' => $alphaCompressed,
        'format' => 'png',
    ];
}

function action03BuildReceiptPdf(array $order, array $items, array $refunds, string $logoPath): string
{
    $image = action03PdfImageFromPng($logoPath);
    $method = (string) ($order['payment_method'] ?? 'Tidak diketahui');
    $title = (string) ($order['order_code'] ?? 'Nota WASIBU');
    $headerLines = [
        ['text' => 'WASIBU — WARUNG SI BUNGSU', 'size' => 15, 'bold' => true],
        ['text' => 'NOTA PEMBAYARAN', 'size' => 12, 'bold' => true],
        ['text' => 'Kode pesanan: ' . $title, 'size' => 10, 'bold' => true],
        ['text' => 'Tanggal transaksi: ' . date('d/m/Y H:i', strtotime((string) $order['created_at'])) . ' WIB', 'size' => 9],
    ];
    foreach ([
        'Pelanggan: ' . (string) $order['customer_name'],
        'Telepon: ' . (string) $order['phone'],
        'Pembayaran: ' . $method . ' — ' . (string) $order['payment_status'],
    ] as $headerText) {
        foreach (explode("\n", wordwrap($headerText, 54, "\n", true)) as $wrappedText) {
            $headerLines[] = ['text' => $wrappedText, 'size' => 9];
        }
    }
    $headerLines = array_merge($headerLines, [
        ['text' => str_repeat('-', 88), 'size' => 8],
        ['text' => 'RINCIAN PESANAN', 'size' => 10, 'bold' => true],
    ]);

    $lines = [];
    foreach ($items as $item) {
        $isPromoComponent = $item['promo_id'] !== null
            && $item['product_id'] !== null
            && (float) $item['unit_price'] === 0.0
            && (float) $item['subtotal'] === 0.0;
        if ($isPromoComponent) {
            continue;
        }
        $name = trim((string) (!empty($item['promo_name_snapshot'])
            ? $item['promo_name_snapshot']
            : $item['product_name_snapshot']));
        if (!empty($item['variant_name_snapshot'])) {
            $name .= ' — ' . (string) $item['variant_name_snapshot'];
        }
        $wrappedName = wordwrap($name, 50, "\n", true);
        foreach (explode("\n", $wrappedName) as $nameLine) {
            $lines[] = ['text' => $nameLine, 'size' => 9, 'bold' => true];
        }
        $lines[] = [
            'text' => (int) $item['quantity'] . ' × ' . action03Money($item['unit_price'])
                . ' = ' . action03Money($item['subtotal']),
            'size' => 9,
        ];
        if (!empty($item['notes'])) {
            foreach (explode("\n", wordwrap('Catatan: ' . (string) $item['notes'], 50, "\n", true)) as $noteLine) {
                $lines[] = ['text' => $noteLine, 'size' => 8];
            }
        }
    }

    $lines[] = ['text' => str_repeat('-', 88), 'size' => 8];
    $lines[] = ['text' => 'Subtotal: ' . action03Money($order['subtotal']), 'size' => 9];
    $discount = max(0, (float) $order['subtotal'] - (float) $order['total']);
    if ($discount > 0) {
        $lines[] = ['text' => 'Diskon: -' . action03Money($discount), 'size' => 9];
    }
    $lines[] = ['text' => 'TOTAL: ' . action03Money($order['total']), 'size' => 12, 'bold' => true];

    if ($refunds) {
        $lines[] = ['text' => 'REFUND TERCATAT', 'size' => 10, 'bold' => true];
        foreach ($refunds as $refund) {
            $refundText = date('d/m/Y H:i', strtotime((string) $refund['created_at'])) . ' WIB — '
                    . action03Money($refund['amount']) . ' — referensi '
                    . ((string) ($refund['reference_no'] ?? '') ?: 'tidak tersedia');
            foreach (explode("\n", wordwrap($refundText, 50, "\n", true)) as $refundLine) {
                $lines[] = ['text' => $refundLine, 'size' => 8];
            }
        }
        $refundTotal = array_sum(array_map(static fn(array $refund): float => (float) $refund['amount'], $refunds));
        $lines[] = ['text' => 'SISA PEMBAYARAN BERSIH: ' . action03Money(max(0, (float) $order['total'] - $refundTotal)), 'size' => 10, 'bold' => true];
    }
    $lines[] = ['text' => 'Nota ini menggunakan data dan harga historis pesanan.', 'size' => 8];

    $pages = [];
    $lineIndex = 0;
    do {
        $pageNumber = count($pages) + 1;
        $y = 780;
        $commands = [];
        if ($pageNumber === 1) {
            $commands[] = 'q 68 0 0 68 50 744 cm /Logo Do Q';
            $header = $headerLines;
            $headerY = 798;
            foreach ($header as $line) {
                $font = !empty($line['bold']) ? 'F2' : 'F1';
                $commands[] = 'BT /' . $font . ' ' . (int) $line['size'] . ' Tf 136 ' . $headerY
                    . ' Td (' . action03PdfEscapeText($line['text']) . ') Tj ET';
                $headerY -= 14;
            }
            $y = min(680, $headerY - 12);
        } else {
            $commands[] = 'BT /F2 11 Tf 50 810 Td (Nota WASIBU - lanjutan) Tj ET';
            $commands[] = 'BT /F1 9 Tf 50 792 Td (' . action03PdfEscapeText($title) . ') Tj ET';
        }

        $capacity = $pageNumber === 1 ? max(1, (int) floor(($y - 50) / 13)) : 54;
        $consumed = 0;
        while ($lineIndex < count($lines) && $consumed < $capacity) {
            $line = $lines[$lineIndex++];
            $font = !empty($line['bold']) ? 'F2' : 'F1';
            $commands[] = 'BT /' . $font . ' ' . (int) $line['size'] . ' Tf 50 ' . $y
                . ' Td (' . action03PdfEscapeText($line['text']) . ') Tj ET';
            $y -= 13;
            $consumed++;
        }
        $commands[] = 'BT /F1 8 Tf 520 25 Td (' . $pageNumber . ') Tj ET';
        $pages[] = implode("\n", $commands);
    } while ($lineIndex < count($lines));

    $objects = [];
    $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $pageIds = [];
    foreach ($pages as $index => $content) {
        $pageId = 7 + ($index * 2);
        $contentId = $pageId + 1;
        $pageIds[] = $pageId . ' 0 R';
        $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> /XObject << /Logo 5 0 R >> >> /Contents ' . $contentId . ' 0 R >>';
        $objects[$contentId] = "<< /Length " . strlen($content) . " >>\nstream\n" . $content . "\nendstream";
    }
    $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $pageIds) . '] /Count ' . count($pages) . ' >>';
    $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
    $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
    if ($image['format'] === 'jpeg') {
        $objects[5] = "<< /Type /XObject /Subtype /Image /Width {$image['width']} /Height {$image['height']} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($image['rgb']) . " >>\nstream\n" . $image['rgb'] . "\nendstream";
        $objects[6] = '<<>>';
    } else {
        $objects[5] = "<< /Type /XObject /Subtype /Image /Width {$image['width']} /Height {$image['height']} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /FlateDecode /SMask 6 0 R /Length " . strlen($image['rgb']) . " >>\nstream\n" . $image['rgb'] . "\nendstream";
        $objects[6] = "<< /Type /XObject /Subtype /Image /Width {$image['width']} /Height {$image['height']} /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /Length " . strlen($image['alpha']) . " >>\nstream\n" . $image['alpha'] . "\nendstream";
    }
    ksort($objects);

    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [0];
    $lastObject = max(array_keys($objects));
    for ($objectId = 1; $objectId <= $lastObject; $objectId++) {
        if (!isset($objects[$objectId])) {
            throw new RuntimeException('Struktur objek PDF nota tidak lengkap.');
        }
        $offsets[$objectId] = strlen($pdf);
        $pdf .= $objectId . " 0 obj\n" . $objects[$objectId] . "\nendobj\n";
    }
    $xrefOffset = strlen($pdf);
    $pdf .= "xref\n0 " . ($lastObject + 1) . "\n0000000000 65535 f \n";
    for ($objectId = 1; $objectId <= $lastObject; $objectId++) {
        $pdf .= str_pad((string) $offsets[$objectId], 10, '0', STR_PAD_LEFT) . " 00000 n \n";
    }
    $pdf .= "trailer\n<< /Size " . ($lastObject + 1) . " /Root 1 0 R >>\nstartxref\n" . $xrefOffset . "\n%%EOF\n";
    return $pdf;
}

