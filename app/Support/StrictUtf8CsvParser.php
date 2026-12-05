<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;

/**
 * Strict RFC-4180 Excel CSV UTF-8 (Comma delimited) validator & parser.
 *
 * Rejects .xlsx, .xls, binary/renamed spreadsheets, non-UTF-8 encodings,
 * semicolon/tab-delimited files, unclosed-quote truncated uploads, and
 * byte/SHA-256/row-count integrity mismatches (network drop protection).
 */
class StrictUtf8CsvParser
{
    public const FORMAT_ERROR_MESSAGE =
        'Invalid file format. Only Excel CSV UTF-8 (Comma delimited) (.csv) files are accepted. Please save your spreadsheet as "CSV UTF-8 (Comma delimited) (*.csv)".';

    /**
     * Validate and parse an uploaded UTF-8 comma-delimited CSV file.
     *
     * @param  UploadedFile  $file
     * @param  array{expected_size?:int|null,expected_sha256?:string|null,expected_row_count?:int|null}  $integrity
     * @return array{
     *     ok: bool,
     *     error_code?: string,
     *     message?: string,
     *     errors?: array<int, array<string, mixed>>,
     *     headers?: array<int, string>,
     *     rows?: array<int, array{row_number:int,values:array<int,string>}>,
     *     sha256?: string,
     *     byte_size?: int,
     *     has_bom?: bool,
     *     row_count?: int
     * }
     */
    public static function parseUploadedFile(UploadedFile $file, array $integrity = []): array
    {
        $ext = strtolower(trim((string) $file->getClientOriginalExtension()));
        if ($ext !== 'csv') {
            return [
                'ok' => false,
                'error_code' => 'INVALID_FILE_FORMAT',
                'message' => self::FORMAT_ERROR_MESSAGE,
            ];
        }

        $path = $file->getRealPath();
        if ($path === false || !is_file($path) || !is_readable($path)) {
            return [
                'ok' => false,
                'error_code' => 'FILE_UNREADABLE',
                'message' => 'Uploaded CSV file could not be read on the server. Please retry.',
            ];
        }

        $rawBytes = @file_get_contents($path);
        if ($rawBytes === false || $rawBytes === '') {
            return [
                'ok' => false,
                'error_code' => 'EMPTY_FILE',
                'message' => 'The uploaded CSV file is empty.',
            ];
        }

        $byteSize = strlen($rawBytes);
        $sha256 = hash('sha256', $rawBytes);

        // 1. Network-drop / partial-upload integrity checks (byte size & SHA-256)
        $expectedSize = isset($integrity['expected_size']) && $integrity['expected_size'] !== null && $integrity['expected_size'] !== ''
            ? (int) $integrity['expected_size']
            : null;
        if ($expectedSize !== null && $expectedSize > 0 && $byteSize !== $expectedSize) {
            return [
                'ok' => false,
                'error_code' => 'UPLOAD_INTEGRITY_MISMATCH',
                'message' => "Upload interrupted or truncated (received {$byteSize} bytes, expected {$expectedSize} bytes). Zero records were saved. Please retry once your connection is stable.",
            ];
        }

        $expectedSha = isset($integrity['expected_sha256']) ? strtolower(trim((string) $integrity['expected_sha256'])) : '';
        if ($expectedSha !== '' && !hash_equals($expectedSha, $sha256)) {
            return [
                'ok' => false,
                'error_code' => 'UPLOAD_INTEGRITY_MISMATCH',
                'message' => 'Upload checksum verification failed (file may have been interrupted during transfer). Zero records were saved. Please retry.',
            ];
        }

        // 2. Reject binary / renamed Excel (.xlsx/.xls) / UTF-16 / UTF-32 / NUL-containing files
        $magicError = self::detectDisallowedBinaryFormat($rawBytes);
        if ($magicError !== null) {
            return [
                'ok' => false,
                'error_code' => 'INVALID_FILE_FORMAT',
                'message' => $magicError,
            ];
        }

        // 3. Strict UTF-8 validation (reject Windows-1252 / ANSI / malformed bytes)
        $hasBom = str_starts_with($rawBytes, "\xEF\xBB\xBF");
        $content = $hasBom ? substr($rawBytes, 3) : $rawBytes;
        if (!mb_check_encoding($content, 'UTF-8')) {
            return [
                'ok' => false,
                'error_code' => 'INVALID_UTF8_ENCODING',
                'message' => 'File is not valid UTF-8. Please save your file in Excel as "CSV UTF-8 (Comma delimited) (*.csv)" and upload again.',
            ];
        }

        // 4. Reject truncated / corrupted unclosed double quotes
        if (self::hasUnclosedQuote($content)) {
            return [
                'ok' => false,
                'error_code' => 'TRUNCATED_OR_MALFORMED_CSV',
                'message' => 'CSV file appears truncated or contains an unclosed quotation mark. Zero records were saved. Please re-export as "CSV UTF-8 (Comma delimited) (*.csv)" and retry.',
            ];
        }

        // 5. Validate header line uses comma delimiter (reject semicolon/tab/pipe CSVs)
        $delimiterError = self::validateCommaHeaderLine($content);
        if ($delimiterError !== null) {
            return [
                'ok' => false,
                'error_code' => 'INVALID_CSV_DELIMITER',
                'message' => $delimiterError,
            ];
        }

        // 6. Strict RFC-4180 parse preserving exact 1-based Excel row numbers
        $parsedRows = self::parseRfc4180Rows($content);
        if (count($parsedRows) < 2) {
            return [
                'ok' => false,
                'error_code' => 'NO_DATA_ROWS',
                'message' => 'The uploaded CSV file does not contain any data rows.',
            ];
        }

        $headerEntry = array_shift($parsedRows);
        $headers = array_map(static fn($h) => trim((string) $h), $headerEntry['values']);
        $headerCount = count($headers);
        if ($headerCount < 2) {
            return [
                'ok' => false,
                'error_code' => 'INVALID_CSV_DELIMITER',
                'message' => 'Header row must contain comma-separated columns. Please save as "CSV UTF-8 (Comma delimited) (*.csv)".',
            ];
        }

        // Filter out completely blank trailing/separator lines & check column overflow
        $dataRows = [];
        $structuralErrors = [];
        foreach ($parsedRows as $entry) {
            $values = $entry['values'];
            $isBlank = true;
            foreach ($values as $cell) {
                if (trim((string) $cell) !== '') {
                    $isBlank = false;
                    break;
                }
            }
            if ($isBlank) {
                continue;
            }

            if (count($values) > $headerCount) {
                $rowNo = $entry['row_number'];
                $actualCount = count($values);
                $structuralErrors[] = [
                    'row' => $rowNo,
                    'code' => trim((string) ($values[1] ?? $values[0] ?? '')),
                    'field' => 'CSV Format',
                    'message' => "Row {$rowNo}: Expected at most {$headerCount} comma-delimited columns but found {$actualCount}. Check for unquoted commas inside text values.",
                ];
            }

            $dataRows[] = $entry;
        }

        if (empty($dataRows)) {
            return [
                'ok' => false,
                'error_code' => 'NO_DATA_ROWS',
                'message' => 'The uploaded CSV file does not contain any product data rows.',
            ];
        }

        // 7. Network-drop / row-count completeness verification
        $expectedRowCount = isset($integrity['expected_row_count']) && $integrity['expected_row_count'] !== null && $integrity['expected_row_count'] !== ''
            ? (int) $integrity['expected_row_count']
            : null;
        $actualRowCount = count($dataRows);
        if ($expectedRowCount !== null && $expectedRowCount > 0 && $actualRowCount !== $expectedRowCount) {
            return [
                'ok' => false,
                'error_code' => 'UPLOAD_INTEGRITY_MISMATCH',
                'message' => "Row count verification failed (server parsed {$actualRowCount} rows, expected {$expectedRowCount} rows). Zero records were saved. Please retry.",
            ];
        }

        if (!empty($structuralErrors)) {
            return [
                'ok' => false,
                'error_code' => 'CSV_STRUCTURE_ERROR',
                'message' => 'CSV import blocked: ' . count($structuralErrors) . ' formatting error(s) detected. Zero records were saved.',
                'errors' => $structuralErrors,
            ];
        }

        return [
            'ok' => true,
            'headers' => $headers,
            'rows' => $dataRows,
            'sha256' => $sha256,
            'byte_size' => $byteSize,
            'has_bom' => $hasBom,
            'row_count' => $actualRowCount,
        ];
    }

    /**
     * Neutralize Excel formula injection while keeping valid numeric negatives
     * and optional Excel barcode text formulas (="001234567890") intact.
     */
    public static function sanitizeExportCell(mixed $value, bool $preserveBarcodeFormula = false): string
    {
        if ($value === null) {
            return '';
        }
        $str = (string) $value;
        if ($str === '') {
            return '';
        }
        if ($preserveBarcodeFormula && preg_match('/^="[^"]+"$/', $str)) {
            return $str;
        }
        $isNegativeNumber = str_starts_with($str, '-') && preg_match('/^-\d+(\.\d+)?$/', $str);
        $firstChar = $str[0];
        if (in_array($firstChar, ['=', '+', '@', "\t", "\r"], true) || ($firstChar === '-' && !$isNegativeNumber)) {
            return "'" . $str;
        }
        return $str;
    }

    /**
     * Format long numeric codes (>=10 digits) or leading-zero numeric codes so
     * Microsoft Excel preserves every digit as text instead of scientific notation.
     */
    public static function formatBarcodeForExcel(mixed $code): string
    {
        $clean = trim((string) $code);
        if ($clean === '') {
            return '';
        }
        if (preg_match('/^\d{10,}$/', $clean) || (strlen($clean) > 1 && $clean[0] === '0' && ctype_digit($clean))) {
            return '="' . $clean . '"';
        }
        return self::sanitizeExportCell($clean);
    }

    private static function detectDisallowedBinaryFormat(string $rawBytes): ?string
    {
        // ZIP container (.xlsx, .xlsm, .ods, .zip)
        if (str_starts_with($rawBytes, "PK\x03\x04") || str_starts_with($rawBytes, "PK\x05\x06") || str_starts_with($rawBytes, "PK\x07\x08")) {
            return self::FORMAT_ERROR_MESSAGE;
        }
        // OLE2 Compound Document (.xls)
        if (str_starts_with($rawBytes, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            return self::FORMAT_ERROR_MESSAGE;
        }
        // UTF-32 / UTF-16 BOM
        if (
            str_starts_with($rawBytes, "\xFF\xFE\x00\x00") ||
            str_starts_with($rawBytes, "\x00\x00\xFE\xFF") ||
            str_starts_with($rawBytes, "\xFF\xFE") ||
            str_starts_with($rawBytes, "\xFE\xFF")
        ) {
            return 'UTF-16/UTF-32 encoded file detected. Please save in Excel strictly as "CSV UTF-8 (Comma delimited) (*.csv)".';
        }
        // PDF or arbitrary binary containing NUL byte
        if (str_starts_with($rawBytes, '%PDF-') || str_contains($rawBytes, "\x00")) {
            return self::FORMAT_ERROR_MESSAGE;
        }
        return null;
    }

    private static function hasUnclosedQuote(string $content): bool
    {
        $inQuotes = false;
        $len = strlen($content);
        for ($i = 0; $i < $len; $i++) {
            if ($content[$i] === '"') {
                if ($inQuotes && $i + 1 < $len && $content[$i + 1] === '"') {
                    $i++; // Escaped quote ""
                } else {
                    $inQuotes = !$inQuotes;
                }
            }
        }
        return $inQuotes;
    }

    private static function validateCommaHeaderLine(string $content): ?string
    {
        // Extract first non-empty line
        $firstLine = '';
        $lines = preg_split('/\r\n|\n|\r/', $content);
        if (!is_array($lines)) {
            return 'Unable to read CSV header row.';
        }
        foreach ($lines as $line) {
            if (trim($line) !== '') {
                $firstLine = $line;
                break;
            }
        }
        if ($firstLine === '') {
            return 'The uploaded CSV file is empty.';
        }

        // Count delimiters outside quotes on the header line
        $commas = 0;
        $semicolons = 0;
        $tabs = 0;
        $pipes = 0;
        $inQuotes = false;
        $len = strlen($firstLine);
        for ($i = 0; $i < $len; $i++) {
            $ch = $firstLine[$i];
            if ($ch === '"') {
                if ($inQuotes && $i + 1 < $len && $firstLine[$i + 1] === '"') {
                    $i++;
                } else {
                    $inQuotes = !$inQuotes;
                }
            } elseif (!$inQuotes) {
                if ($ch === ',') {
                    $commas++;
                } elseif ($ch === ';') {
                    $semicolons++;
                } elseif ($ch === "\t") {
                    $tabs++;
                } elseif ($ch === '|') {
                    $pipes++;
                }
            }
        }

        if ($commas === 0) {
            if ($semicolons > 0 || $tabs > 0 || $pipes > 0) {
                return 'File is not comma-delimited (semicolon/tab/pipe separator detected). Only Excel "CSV UTF-8 (Comma delimited) (*.csv)" format is accepted.';
            }
            return 'Invalid CSV header: no comma-delimited columns detected. Only Excel "CSV UTF-8 (Comma delimited) (*.csv)" format is accepted.';
        }

        return null;
    }

    /**
     * RFC-4180 compliant parser that handles quoted commas, escaped quotes (""),
     * and embedded newlines while preserving accurate 1-based logical row numbers.
     *
     * @return array<int, array{row_number:int,values:array<int,string>}>
     */
    private static function parseRfc4180Rows(string $content): array
    {
        $rows = [];
        $currentRow = [];
        $currentCell = '';
        $inQuotes = false;
        $rowNumber = 1;
        $len = strlen($content);

        for ($i = 0; $i < $len; $i++) {
            $ch = $content[$i];
            if ($inQuotes) {
                if ($ch === '"') {
                    if ($i + 1 < $len && $content[$i + 1] === '"') {
                        $currentCell .= '"';
                        $i++;
                    } else {
                        $inQuotes = false;
                    }
                } else {
                    $currentCell .= $ch;
                }
            } else {
                if ($ch === '"' && $currentCell === '') {
                    $inQuotes = true;
                } elseif ($ch === ',') {
                    $currentRow[] = $currentCell;
                    $currentCell = '';
                } elseif ($ch === "\r" || $ch === "\n") {
                    if ($ch === "\r" && $i + 1 < $len && $content[$i + 1] === "\n") {
                        $i++;
                    }
                    $currentRow[] = $currentCell;
                    $rows[] = [
                        'row_number' => $rowNumber,
                        'values' => $currentRow,
                    ];
                    $rowNumber++;
                    $currentRow = [];
                    $currentCell = '';
                } else {
                    $currentCell .= $ch;
                }
            }
        }

        if ($currentCell !== '' || !empty($currentRow)) {
            $currentRow[] = $currentCell;
            $rows[] = [
                'row_number' => $rowNumber,
                'values' => $currentRow,
            ];
        }

        return $rows;
    }
}
