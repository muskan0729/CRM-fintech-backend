<?php

namespace App\Services\Payin;

use App\Services\Payin\Contracts\PayinProviderInterface;
use App\Services\Payin\Providers\AirpayAllProvider;
use App\Services\Payin\Providers\AirpayProvider;
use App\Services\Payin\Providers\EvahProvider;
use App\Services\Payin\Providers\OmishaProvider;
use App\Services\Payin\Providers\EbookProvider;
use App\Services\Payin\Providers\SoulfulProvider;
use App\Services\Payin\Providers\NxtProvider;
use App\Services\Payin\Providers\E2payProvider;

use InvalidArgumentException;

class PayinFactory
{
    public function __construct(private PayinService $payinService) {}

    public function make(string $providerName): PayinProviderInterface
    {
        $providerName = trim($providerName);

        return match ($providerName) {
            'Airpay_all' => new AirpayAllProvider($this->payinService),
            'Airpay'     => new AirpayProvider($this->payinService),
            'Evah'       => new EvahProvider($this->payinService),
            'Omisha'     => new OmishaProvider($this->payinService),
            'Ebook'      => new EbookProvider($this->payinService),
            'Soulful'    => new SoulfulProvider($this->payinService),
            'nxt'        => new NxtProvider($this->payinService),
            'E2PAY'      => new E2payProvider($this->payinService),
            default      => throw new InvalidArgumentException("Unsupported provider: {$providerName}")
        };
    }
}