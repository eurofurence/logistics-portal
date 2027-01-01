<?php

namespace App\Services;

use App\Settings\FeatureSettings;
use App\Settings\GeneralSettings;
use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use SplTempFileObject;

class BillExchangeRates
{
    private const ENDPOINT = 'https://data-api.ecb.europa.eu/service/data/EXR/D..EUR.SP00.A';

    /** @return array{rate: string, date: string}|null */
    public function forInvoice(string $currency, string $invoiceDate, string $settlementCurrency = 'EUR'): ?array
    {
        if (! app(FeatureSettings::class)->foreign_currency_bills
            || $currency === $settlementCurrency || ! isset(GeneralSettings::CURRENCIES[$currency], GeneralSettings::CURRENCIES[$settlementCurrency])
            || ! preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $invoiceDate)) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $invoiceDate);

        if ($date === false || $date->format('Y-m-d') !== $invoiceDate
            || $invoiceDate > ApplicationTime::now()->toDateString()) {
            return null;
        }

        $ratesByDate = $this->referenceRates($date->modify('-14 days')->format('Y-m-d'), $invoiceDate);

        foreach ($ratesByDate as $observedOn => $rates) {
            $rates['EUR'] = '1';

            if (! isset($rates[$currency], $rates[$settlementCurrency])) {
                continue;
            }

            $rate = bcround(bcdiv($rates[$settlementCurrency], $rates[$currency], 6), 5);

            if (bccomp($rate, '0.00001', 5) >= 0 && bccomp($rate, '99999999.99999', 5) <= 0) {
                return ['rate' => $rate, 'date' => $observedOn];
            }
        }

        return null;
    }

    /** @return array<string, array<string, string>> */
    private function referenceRates(string $firstDate, string $lastDate): array
    {
        $cacheKey = "bills:ecb-reference-rates:{$lastDate}";
        $ratesByDate = Cache::get($cacheKey);

        if ($ratesByDate !== null) {
            return $ratesByDate;
        }

        try {
            $response = Http::accept('text/csv')->connectTimeout(3)->timeout(10)->withoutRedirecting()
                ->get(self::ENDPOINT, [
                    'startPeriod' => $firstDate,
                    'endPeriod' => $lastDate,
                    'detail' => 'dataonly',
                    'format' => 'csvdata',
                ]);
        } catch (ConnectionException) {
            return [];
        }

        if (! $response->successful()) {
            return [];
        }

        $ratesByDate = $this->parseReferenceRates($response->body(), $firstDate, $lastDate);

        if ($ratesByDate !== []) {
            Cache::put($cacheKey, $ratesByDate, now()->addHour());
        }

        return $ratesByDate;
    }

    /** @return array<string, array<string, string>> */
    private function parseReferenceRates(string $body, string $firstDate, string $lastDate): array
    {
        $csv = new SplTempFileObject;
        $csv->fwrite($body);
        $csv->rewind();
        $header = $csv->fgetcsv(escape: '');

        if ($header === false || array_diff(['CURRENCY', 'CURRENCY_DENOM', 'TIME_PERIOD', 'OBS_VALUE'], $header) !== []) {
            return [];
        }

        $ratesByDate = [];

        while (($row = $csv->fgetcsv(escape: '')) !== false) {
            if (count($row) !== count($header)) {
                continue;
            }

            $observation = array_combine($header, $row);
            $observedCurrency = $observation['CURRENCY'] ?? '';
            $observedOn = $observation['TIME_PERIOD'] ?? '';
            $unitsPerEuro = $observation['OBS_VALUE'] ?? '';

            if (! isset(GeneralSettings::CURRENCIES[$observedCurrency]) || $observedCurrency === 'EUR'
                || $observation['CURRENCY_DENOM'] !== 'EUR'
                || ! preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $observedOn)
                || $observedOn < $firstDate || $observedOn > $lastDate
                || ! preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', $unitsPerEuro) || trim($unitsPerEuro, '0.') === '') {
                continue;
            }

            $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $observedOn);

            if ($parsedDate === false || $parsedDate->format('Y-m-d') !== $observedOn) {
                continue;
            }

            $ratesByDate[$observedOn][$observedCurrency] = $unitsPerEuro;
        }

        krsort($ratesByDate);

        return $ratesByDate;
    }
}
