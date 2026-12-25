<?php

namespace App\Services\Documents\Pdf;

interface DocumentPdfRenderer
{
    /**
     * Mengubah payload siap cetak (hasil PdfPayloadBuilder) menjadi byte PDF.
     * Renderer tidak melakukan query database dan tidak menulis berkas.
     *
     * @param  array<string, mixed>  $payload
     */
    public function render(array $payload): string;
}
