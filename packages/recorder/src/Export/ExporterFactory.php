<?php

declare(strict_types=1);

namespace Recorder\Export;

/**
 * Asks every factory it was given. No exporter is part of this package.
 */
final class ExporterFactory
{
    /** Exporters that live in packages of their own. Used by fromDsn() and to say what to install. */
    private const BRIDGES = [
        'otlp' => ['Recorder\Bridge\Otlp\OtlpExporterFactory', 'recorder/otlp-exporter'],
        'otlps' => ['Recorder\Bridge\Otlp\OtlpExporterFactory', 'recorder/otlp-exporter'],
    ];

    /**
     * @param iterable<ExporterFactoryInterface> $factories
     */
    public function __construct(private readonly iterable $factories)
    {
    }

    /**
     * For use without a container: every installed bridge.
     */
    public static function fromDsn(#[\SensitiveParameter] string $dsn): ExporterInterface
    {
        $factories = [];
        foreach (self::bridgeClasses() as $class) {
            // Checked at runtime: the bridge is another package and may be missing or older.
            if (is_a($class, ExporterFactoryInterface::class, true)) {
                $factories[] = new $class();
            }
        }

        return (new self($factories))->createExporter($dsn);
    }

    public function createExporter(#[\SensitiveParameter] string $dsn): ExporterInterface
    {
        foreach ($this->factories as $factory) {
            if ($factory->supports($dsn)) {
                return $factory->createExporter($dsn);
            }
        }
        $scheme = strstr($dsn, '://', true) ?: '';
        if (isset(self::BRIDGES[$scheme])) {
            throw new \LogicException(\sprintf('No exporter for "%s://" is installed. Try running "composer require %s".', $scheme, self::BRIDGES[$scheme][1]));
        }

        // The DSN can hold a token: only its scheme is named.
        throw new \InvalidArgumentException(\sprintf('Unsupported exporter DSN "%s".', preg_replace('#://.*#s', '://…', $dsn)));
    }

    /**
     * @return list<string>
     */
    private static function bridgeClasses(): array
    {
        return array_values(array_unique(array_column(self::BRIDGES, 0)));
    }
}
