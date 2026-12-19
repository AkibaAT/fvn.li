<?php

declare(strict_types=1);

namespace App\Models\Concerns;

trait HasGamePricing
{
    public function getCurrentPriceAttribute(): ?float
    {
        if (! $this->is_paid || $this->min_price === null) {
            return null;
        }

        if ($this->is_on_sale && $this->sale_discount_percent) {
            return round($this->min_price * (1 - $this->sale_discount_percent / 100), 2);
        }

        return $this->min_price;
    }

    public function getOriginalPriceAttribute(): ?float
    {
        if (! $this->is_paid || $this->min_price === null) {
            return null;
        }

        // min_price always represents the original/base price
        return $this->min_price;
    }

    public function getDiscountPercentageAttribute(): ?int
    {
        return $this->sale_discount_percent;
    }

    /**
     * Format a price with the game's currency
     */
    public function formatPrice(?float $price): ?string
    {
        if ($price === null) {
            return null;
        }

        $currency = $this->currency ?? 'USD';

        // Common currency symbols
        $symbols = [
            'USD' => '$',
            'EUR' => '€',
            'JPY' => '¥',
        ];

        $symbol = $symbols[$currency] ?? $currency . ' ';
        $decimals = $currency === 'JPY' ? 0 : 2;

        return $symbol . number_format($price, $decimals);
    }

    public function getFormattedCurrentPriceAttribute(): ?string
    {
        return $this->formatPrice($this->current_price);
    }

    public function getFormattedOriginalPriceAttribute(): ?string
    {
        return $this->formatPrice($this->original_price);
    }

    public function getBestPricePlatformAttribute(): ?string
    {
        $best = $this->selectBestPlatformPricing();

        return $best !== null ? $best['platform'] : $this->platform;
    }

    /**
     * Record pricing for a specific store platform and recalculate the winning
     * ("best price") top-level pricing attributes on the game.
     *
     * @param  array{is_paid?: bool, min_price?: float|int|null, currency?: string|null, is_on_sale?: bool, sale_discount_percent?: int|null}  $pricing
     */
    public function setPlatformPricing(string $platform, array $pricing): void
    {
        $isPaid = (bool) ($pricing['is_paid'] ?? false);
        $minPrice = array_key_exists('min_price', $pricing) && $pricing['min_price'] !== null
            ? round((float) $pricing['min_price'], 2)
            : ($isPaid ? null : 0.0);
        $currency = strtoupper((string) ($pricing['currency'] ?? 'USD'));
        $discount = isset($pricing['sale_discount_percent']) && (int) $pricing['sale_discount_percent'] > 0
            ? (int) $pricing['sale_discount_percent']
            : null;
        $isOnSale = $isPaid && (bool) ($pricing['is_on_sale'] ?? false) && $discount !== null;

        $allPricing = is_array($this->platform_pricing) ? $this->platform_pricing : [];
        $allPricing[$platform] = [
            'is_paid' => $isPaid,
            'min_price' => $minPrice,
            'currency' => $currency,
            'is_on_sale' => $isOnSale,
            'sale_discount_percent' => $isOnSale ? $discount : null,
            'updated_at' => now()->toISOString(),
        ];

        $this->platform_pricing = $allPricing;
        $this->resolveBestPricing();
    }

    /**
     * Build a normalized pricing snapshot from the game's top-level columns.
     * Useful when migrating or merging games that don't yet have platform_pricing populated.
     *
     * @return array{is_paid: bool, min_price: ?float, currency: string, is_on_sale: bool, sale_discount_percent: ?int}|null
     */
    public function snapshotCurrentPricing(): ?array
    {
        if (! $this->is_paid && $this->min_price === null) {
            return null;
        }

        $isPaid = (bool) $this->is_paid;
        $discount = $isPaid && $this->is_on_sale && $this->sale_discount_percent
            ? (int) $this->sale_discount_percent
            : null;

        return [
            'is_paid' => $isPaid,
            'min_price' => $this->min_price !== null ? round((float) $this->min_price, 2) : ($isPaid ? null : 0.0),
            'currency' => strtoupper((string) ($this->currency ?? 'USD')),
            'is_on_sale' => $discount !== null,
            'sale_discount_percent' => $discount,
        ];
    }

    /**
     * Resolve the best available price across all entries in platform_pricing
     * and write it to the top-level pricing columns.
     */
    public function resolveBestPricing(): void
    {
        $best = $this->selectBestPlatformPricing();
        if ($best === null) {
            return;
        }

        $entry = $best['entry'];
        $this->is_paid = (bool) ($entry['is_paid'] ?? false);
        $this->min_price = array_key_exists('min_price', $entry) && $entry['min_price'] !== null
            ? round((float) $entry['min_price'], 2)
            : ($this->is_paid ? null : 0.0);
        $this->currency = strtoupper((string) ($entry['currency'] ?? 'USD'));
        $this->is_on_sale = $this->is_paid && (bool) ($entry['is_on_sale'] ?? false);
        $this->sale_discount_percent = $this->is_on_sale && ! empty($entry['sale_discount_percent'])
            ? (int) $entry['sale_discount_percent']
            : null;
    }

    /**
     * @return array{platform: string, entry: array<string, mixed>}|null
     */
    protected function selectBestPlatformPricing(): ?array
    {
        $allPricing = is_array($this->platform_pricing) ? $this->platform_pricing : [];
        if ($allPricing === []) {
            return null;
        }

        $primaryPlatform = $this->platform;
        $primaryCurrency = isset($allPricing[$primaryPlatform]['currency'])
            ? strtoupper((string) $allPricing[$primaryPlatform]['currency'])
            : null;

        $bestPlatform = null;
        $bestEntry = null;
        $bestEffective = null;

        foreach ($allPricing as $platform => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $effective = $this->computeEntryEffectivePrice($entry);

            if ($bestEntry === null) {
                $bestPlatform = (string) $platform;
                $bestEntry = $entry;
                $bestEffective = $effective;

                continue;
            }

            if ($this->isBetterPricingCandidate(
                (string) $platform,
                $entry,
                $effective,
                $bestPlatform,
                $bestEntry,
                $bestEffective,
                $primaryPlatform,
                $primaryCurrency
            )) {
                $bestPlatform = (string) $platform;
                $bestEntry = $entry;
                $bestEffective = $effective;
            }
        }

        if ($bestPlatform === null || $bestEntry === null) {
            return null;
        }

        return [
            'platform' => $bestPlatform,
            'entry' => $bestEntry,
        ];
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function computeEntryEffectivePrice(array $entry): ?float
    {
        if (! ($entry['is_paid'] ?? false)) {
            return 0.0;
        }

        if (! isset($entry['min_price']) || $entry['min_price'] === null) {
            return null;
        }

        $base = (float) $entry['min_price'];
        if (($entry['is_on_sale'] ?? false) && ! empty($entry['sale_discount_percent'])) {
            return round($base * (1 - ((int) $entry['sale_discount_percent']) / 100), 2);
        }

        return round($base, 2);
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $current
     */
    private function isBetterPricingCandidate(
        string $candidatePlatform,
        array $candidate,
        ?float $candidateEffective,
        string $currentPlatform,
        array $current,
        ?float $currentEffective,
        ?string $primaryPlatform,
        ?string $primaryCurrency
    ): bool {
        // Known numeric price beats unknown price.
        if ($candidateEffective !== null && $currentEffective === null) {
            return true;
        }
        if ($candidateEffective === null && $currentEffective !== null) {
            return false;
        }
        if ($candidateEffective === null && $currentEffective === null) {
            return $candidatePlatform === $primaryPlatform && $currentPlatform !== $primaryPlatform;
        }

        // Free always beats paid regardless of currency.
        $candidateFree = ! ($candidate['is_paid'] ?? false);
        $currentFree = ! ($current['is_paid'] ?? false);
        if ($candidateFree !== $currentFree) {
            return $candidateFree;
        }

        // For paid games in different currencies, avoid comparing raw numbers across
        // incompatible currencies (e.g. JPY vs USD); prefer the primary platform's currency.
        $candidateCurrency = strtoupper((string) ($candidate['currency'] ?? 'USD'));
        $currentCurrency = strtoupper((string) ($current['currency'] ?? 'USD'));
        if (! $candidateFree && $candidateCurrency !== $currentCurrency) {
            if ($primaryCurrency !== null && $candidateCurrency === $primaryCurrency && $currentCurrency !== $primaryCurrency) {
                return true;
            }
            if ($primaryCurrency !== null && $currentCurrency === $primaryCurrency && $candidateCurrency !== $primaryCurrency) {
                return false;
            }

            return $candidatePlatform === $primaryPlatform && $currentPlatform !== $primaryPlatform;
        }

        if ($candidateEffective < $currentEffective) {
            return true;
        }
        if ($candidateEffective > $currentEffective) {
            return false;
        }

        // Same effective price: prefer an active sale (higher discount first).
        $candidateSale = (bool) ($candidate['is_on_sale'] ?? false);
        $currentSale = (bool) ($current['is_on_sale'] ?? false);
        if ($candidateSale !== $currentSale) {
            return $candidateSale;
        }
        if ($candidateSale && $currentSale) {
            $candidateDiscount = (int) ($candidate['sale_discount_percent'] ?? 0);
            $currentDiscount = (int) ($current['sale_discount_percent'] ?? 0);
            if ($candidateDiscount !== $currentDiscount) {
                return $candidateDiscount > $currentDiscount;
            }
        }

        // Final tie-breaker: primary platform wins.
        return $candidatePlatform === $primaryPlatform && $currentPlatform !== $primaryPlatform;
    }
}
