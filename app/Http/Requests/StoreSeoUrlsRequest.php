<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreSeoUrlsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'seo_property_id' => ['required', 'integer', 'exists:seo_properties,id'],
            'urls_text' => ['nullable', 'string', 'max:200000'],
            'urls_file' => ['nullable', 'file', 'mimes:csv,txt', 'max:2048'],
        ];
    }

    /**
     * Parse unique valid HTTP/HTTPS URLs from bulk textarea and/or uploaded CSV/TXT file.
     *
     * @return array{urls: array<int, string>, source: string, invalid_count: int}
     */
    public function extractValidUrls(): array
    {
        $rawCandidates = [];
        $source = 'manual';

        $text = (string) $this->input('urls_text', '');
        if (trim($text) !== '') {
            $lines = preg_split('/[\r\n,;]+/', $text) ?: [];
            foreach ($lines as $line) {
                $rawCandidates[] = trim($line);
            }
        }

        if ($this->hasFile('urls_file') && $this->file('urls_file')?->isValid()) {
            $source = 'csv';
            $handle = fopen($this->file('urls_file')->getRealPath(), 'r');
            if ($handle !== false) {
                while (($row = fgetcsv($handle)) !== false) {
                    foreach ($row as $cell) {
                        $cellTrimmed = trim((string) $cell);
                        if ($cellTrimmed !== '') {
                            $rawCandidates[] = $cellTrimmed;
                        }
                    }
                }
                fclose($handle);
            }
        }

        $valid = [];
        $invalidCount = 0;

        foreach ($rawCandidates as $candidate) {
            $clean = trim($candidate, " \t\n\r\0\x0B\"'");
            if ($clean === '') {
                continue;
            }

            if (strtolower($clean) === 'url') {
                continue;
            }

            if (preg_match('#^https?://#i', $clean) === 1 && filter_var($clean, FILTER_VALIDATE_URL) !== false) {
                $valid[] = $clean;
            } else {
                $invalidCount++;
            }
        }

        return [
            'urls' => array_values(array_unique($valid)),
            'source' => $source,
            'invalid_count' => $invalidCount,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'seo_property_id.required' => 'Pilih properti SEO target terlebih dahulu.',
            'seo_property_id.exists' => 'Properti SEO tidak ditemukan.',
            'urls_file.mimes' => 'File impor hanya mendukung format .csv atau .txt.',
        ];
    }
}
