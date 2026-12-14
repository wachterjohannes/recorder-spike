<?php

declare(strict_types=1);

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function getCacheDir(): string
    {
        return $this->getProjectDir().'/var/cache/'.$this->environment.($_SERVER['RECORDER_VARIANT'] ?? '');
    }

    // One container class per variant, so bench/gap/paired.php can boot several variants in one process.
    protected function getContainerClass(): string
    {
        return parent::getContainerClass().($_SERVER['RECORDER_VARIANT'] ?? '');
    }
}
