<?php

declare(strict_types=1);

namespace App\Integration\Core\TextExtraction;

final readonly class TikaOptions
{
    final public const string PDF_OCR_AUTO = 'auto';
    final public const string PDF_OCR_NONE = 'no_ocr';
    final public const string PDF_OCR_ONLY = 'ocr_only';
    final public const string PDF_OCR_AND_TEXT = 'ocr_and_text';

    final public const array PDF_OCR_STRATEGIES = [
        self::PDF_OCR_AUTO,
        self::PDF_OCR_NONE,
        self::PDF_OCR_ONLY,
        self::PDF_OCR_AND_TEXT,
    ];

    /**
     * @param string[] $languages Tesseract language codes
     * @param int      $duration  seconds the whole extraction may take (HTTP request)
     */
    public function __construct(
        public array $languages = ['eng'],
        public bool $ocr = true,
        public string $pdfOcrStrategy = self::PDF_OCR_AUTO,
        public int $maxLength = 500000,
        public int $ocrTimeout = 300,
        public int $duration = 600,
    ) {
    }
}
