<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Smalot\PdfParser\Parser as PdfParser;
use ZipArchive;

class DocumentTextExtractorService
{
    /**
     * Extract plain text from an uploaded document (.pdf, .docx, .txt, .csv).
     *
     * @throws \RuntimeException when the file format cannot be parsed
     */
    public function extractText(UploadedFile $file): string
    {
        $ext = strtolower((string) $file->getClientOriginalExtension());
        $path = $file->getRealPath();

        if (! $path || ! is_file($path)) {
            throw new \RuntimeException('Uploaded file could not be read.');
        }

        return $this->extractTextFromPath($path, $ext);
    }

    public function extractTextFromPath(string $path, string $ext): string
    {
        return match (strtolower($ext)) {
            'txt', 'csv' => $this->normalizeText((string) file_get_contents($path)),
            'pdf' => $this->extractFromPdf($path),
            'docx' => $this->extractFromDocx($path),
            'doc' => $this->extractFromLegacyDoc($path),
            default => throw new \RuntimeException("Unsupported file type: .{$ext}. Please upload PDF, DOCX, CSV, or TXT."),
        };
    }

    /**
     * Parse structured rows from a CSV/TSV file.
     *
     * @return array<int, array<string, mixed>>
     */
    public function parseCsvQuestions(string $path): array
    {
        $content = (string) file_get_contents($path);
        if (trim($content) === '') {
            return [];
        }

        $delimiter = ',';
        if (substr_count($content, "\t") > substr_count($content, ',')) {
            $delimiter = "\t";
        } elseif (substr_count($content, ';') > substr_count($content, ',')) {
            $delimiter = ';';
        }

        $handle = fopen($path, 'r');
        if ($handle === false) {
            throw new \RuntimeException('Could not open the CSV file.');
        }

        // Skip header row
        fgetcsv($handle, 0, $delimiter);

        $questions = [];
        while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            if (count($row) < 2) {
                continue;
            }

            [
                $qType,
                $questionText,
                $optA,
                $optB,
                $optC,
                $optD,
                $optE,
                $correctAns,
                $marks,
            ] = array_pad($row, 9, null);

            $questionText = trim((string) ($questionText ?? ''));
            if ($questionText === '') {
                continue;
            }

            $qType = strtolower(trim((string) ($qType ?? 'mcq')));
            $qType = str_replace([' ', '-'], '_', $qType);
            if (in_array($qType, ['multiple_choice', 'multiple_choices', 'objective'], true)) {
                $qType = 'mcq';
            }
            if (! in_array($qType, \App\Enums\QuestionType::values(), true)) {
                continue;
            }

            $normalizedCorrect = trim((string) ($correctAns ?? ''));
            if ($qType === \App\Enums\QuestionType::Mcq->value) {
                $normalizedCorrect = strtoupper(substr($normalizedCorrect, 0, 1));
            }
            $normalizedCorrect = $normalizedCorrect !== '' ? $normalizedCorrect : null;

            $options = [];
            if ($qType === \App\Enums\QuestionType::Mcq->value) {
                foreach (['A' => $optA, 'B' => $optB, 'C' => $optC, 'D' => $optD, 'E' => $optE] as $key => $val) {
                    $valTrimmed = trim((string) ($val ?? ''));
                    if ($valTrimmed !== '') {
                        $options[] = [
                            'key' => $key,
                            'text' => $valTrimmed,
                            'is_correct' => $key === $normalizedCorrect,
                        ];
                    }
                }
            }

            $questions[] = [
                'question_type' => $qType,
                'question_text' => $questionText,
                'options' => $options,
                'correct_answer' => $normalizedCorrect,
                'model_answer' => $qType !== 'mcq' ? $normalizedCorrect : null,
                'suggested_marks' => max(1, (int) ($marks ?? 1)),
                'difficulty' => 'medium',
            ];
        }

        fclose($handle);

        return $questions;
    }

    private function extractFromPdf(string $path): string
    {
        try {
            $parser = new PdfParser();
            $pdf = $parser->parseFile($path);
            $text = $this->normalizeText($pdf->getText());

            if ($text === '') {
                throw new \RuntimeException('This PDF appears to be scanned/image-only or empty. Please upload a text-based PDF or DOCX.');
            }

            return $text;
        } catch (\RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new \RuntimeException('Could not parse PDF file: ' . $e->getMessage());
        }
    }

    private function extractFromDocx(string $path): string
    {
        if (! class_exists(ZipArchive::class)) {
            throw new \RuntimeException('ZIP extension is required to read .docx files.');
        }

        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \RuntimeException('Could not open .docx archive.');
        }

        $xmlContent = $zip->getFromName('word/document.xml');
        $zip->close();

        if ($xmlContent === false || $xmlContent === '') {
            throw new \RuntimeException('Could not find document content inside .docx file.');
        }

        // Preserve paragraph and line breaks before stripping XML tags
        $xmlContent = str_replace(['</w:p>', '</w:tr>', '<w:br/>', '<w:br />'], "\n", $xmlContent);
        $xmlContent = str_replace(['</w:tc>', '<w:tab/>', '<w:tab />'], "\t", $xmlContent);
        $text = strip_tags($xmlContent);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8');

        $normalized = $this->normalizeText($text);
        if ($normalized === '') {
            throw new \RuntimeException('The .docx file appears to be empty.');
        }

        return $normalized;
    }

    private function extractFromLegacyDoc(string $path): string
    {
        $raw = (string) file_get_contents($path);
        // Check if it's actually a docx or plain text saved as .doc
        if (str_starts_with($raw, 'PK')) {
            return $this->extractFromDocx($path);
        }

        // Try extracting readable UTF-8/ASCII sequences from binary .doc
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\xFF]+/', ' ', $raw) ?? '';
        $cleaned = $this->normalizeText($cleaned);

        if (mb_strlen($cleaned) < 20) {
            throw new \RuntimeException('Legacy binary .doc files cannot be parsed reliably. Please save as .docx or .pdf and upload again.');
        }

        return $cleaned;
    }

    private function normalizeText(string $text): string
    {
        // Strip UTF-8 BOM if present
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace("/[ \t]+/", ' ', $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }
}
