<?php

declare(strict_types=1);

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function boot(): void
    {
        parent::boot();

        if ($this->environment === 'prod') {
            $secret = $this->container->getParameter('kernel.secret');
            if ($secret === 'change-me-in-env-local') {
                throw new \RuntimeException('APP_SECRET must be changed from default value in production.');
            }
        }
    }
}
