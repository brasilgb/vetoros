<?php

namespace App\Support;

/**
 * Converte o que o usuário digita ou o leitor envia em um número de OS (order_number).
 *
 * Aceita "404", "#404", "OS #404", "OS 404" e a etiqueta EAN-13 completa da OS. Entradas
 * curtas nunca são interpretadas como EAN: "406" completado com zeros forma um EAN-13 válido
 * da OS 40, o que fazia a busca devolver a OS errada.
 */
final class OrderNumberSearch
{
    /** Leitores podem omitir o zero inicial do EAN-13 (leitura como UPC-A). */
    private const MIN_BARCODE_DIGITS = 12;

    public static function normalize(mixed $value): ?int
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $value = trim((string) $value);

        if ($barcode = self::barcode($value)) {
            return (int) Ean13::payload($barcode);
        }

        if (! preg_match('/^(?:OS\s*[-:]?\s*)?#?\s*(\d{1,9})$/iu', $value, $matches)) {
            return null;
        }

        $number = (int) $matches[1];

        return $number > 0 ? $number : null;
    }

    /** EAN-13 válido, apenas quando a entrada tem o tamanho de uma leitura de etiqueta. */
    public static function barcode(string $value): ?string
    {
        $value = trim($value);

        if (! preg_match('/^\d{'.self::MIN_BARCODE_DIGITS.',13}$/', $value)) {
            return null;
        }

        return Ean13::normalize($value);
    }
}
