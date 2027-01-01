<?php

namespace App\Services;

use App\Settings\GeneralSettings;
use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use SplTempFileObject;

class BillExchangeRates
{
    /** @return array{rate: string, date: string}|null */
    public function forInvoice(string $currency, string $invoiceDate, string $settlementCurrency = 'EUR'): ?array
    {
        if ($currency === $settlementCurrency || ! isset(GeneralSettings::CURRENCIES[$currency], GeneralSettings::CURRENCIES[$settlementCurrency])
            || ! preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $invoiceDate)) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $invoiceDate);

        if ($date === false || $date->format('Y-m-d') !== $invoiceDate
            || $invoiceDate > ApplicationTime::now()->toDateString()) {
            return null;
        }

        $cacheKey = "bills:ecb-exchange-rate:{$currency}:{$settlementCurrency}:{$invoiceDate}";
        $quote = Cache::get($cacheKey);

        if ($quote !== null) {
            return $quote;
        }

        $firstDate = $date->modify('-14 days')->format('Y-m-d');
        $series = array_values(array_diff([$currency, $settlementCurrency], ['EUR']));
        $keys = implode('+', $series);

        try {
            $response = Http::accept('text/csv')->connectTimeout(2)->timeout(4)->withoutRedirecting()
                ->get("https://data-api.ecb.europa.eu/service/data/EXR/D.{$keys}.EUR.SP00.A", [
                    'startPeriod' => $firstDate,
                    'endPeriod' => $invoiceDate,
                    'format' => 'csvdata',
                ]);
        } catch (ConnectionException) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $quote = $this->latestQuote($response->body(), $currency, $settlementCurrency, $firstDate, $invoiceDate);

        if ($quote !== null) {
            Cache::put($cacheKey, $quote, now()->addHour());
        }

        return $quote;
    }

    /** @return array{rate: string, date: string}|null */
    private function latestQuote(string $body, string $currency, string $settlementCurrency, string $firstDate, string $lastDate): ?array
    {
        $csv = new SplTempFileObject;
        $csv->fwrite($body);
        $csv->rewind();
        $header = $csv->fgetcsv(escape: '');

        if ($header === false || array_diff(['CURRENCY', 'CURRENCY_DENOM', 'TIME_PERIOD', 'OBS_VALUE'], $header) !== []) {
            return null;
        }

        $ratesByDate = [];

        while (($row = $csv->fgetcsv(escape: '')) !== false) {
            if (count($row) !== count($header)) {
                continue;
            }

            $observation = array_combine($header, $row);
            $observedCurrency = $observation['CURRENCY'];
            $observedOn = $observation['TIME_PERIOD'] ?? '';
            $unitsPerEuro = $observation['OBS_VALUE'] ?? '';

            if (! in_array($observedCurrency, [$currency, $settlementCurrency], true) || $observedCurrency === 'EUR'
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

        foreach ($ratesByDate as $observedOn => $rates) {
            $rates['EUR'] = '1';

            if (! isset($rates[$currency], $rates[$settlementCurrency])) {
                continue;
            }

            $rate = bcround(bcdiv($rates[$settlementCurrency], $rates[$currency], 6), 5);

            if (bccomp($rate, '0.00001', 5) < 0 || bccomp($rate, '99999999.99999', 5) > 0) {
                continue;
            }

            return ['rate' => $rate, 'date' => $observedOn];
        }

        return null;
    }
}
