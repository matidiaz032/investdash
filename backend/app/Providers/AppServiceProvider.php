<?php

namespace App\Providers;

use App\Domain\Calendar\HolidayProvider;
use App\Services\Statements\MastercardParser;
use App\Services\Statements\NaranjaXParser;
use App\Services\Statements\PdfTextExtractor;
use App\Services\Statements\PythonPdfTextExtractor;
use App\Services\Statements\StatementParserRegistry;
use App\Services\Statements\VisaParser;
use App\Services\Calendar\DbHolidayProvider;
use App\Services\Income\IncomeParams;
use App\Services\Classification\KindResolver;
use App\Services\Classification\KindSuggester;
use App\Services\Fund\Legacy\JsonFileLegacyStoreSource;
use App\Services\Fund\Legacy\LegacyFundImporter;
use App\Services\Fund\Legacy\LegacyStoreSource;
use App\Domain\Inflation\TrendEstimator;
use App\Services\Inflation\InflationService;
use App\Services\Fx\DolarApiFetcher;
use App\Services\Fx\FxRateFetcher;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Acá se "cablea" el grafo de dependencias: qué implementación concreta
     * resuelve el contenedor cuando alguien pide una interfaz.
     */
    public function register(): void
    {
        $this->app->bind(
            LegacyStoreSource::class,
            fn () => new JsonFileLegacyStoreSource(config('investdash.legacy_store_path')),
        );

        $this->app->bind(
            LegacyFundImporter::class,
            fn () => new LegacyFundImporter(config('investdash.fund_target_months')),
        );

        $this->app->bind(KindSuggester::class, function () {
            $c = config('investdash.classification');

            return new KindSuggester($c['hints'], (float) $c['min_presence'], (float) $c['max_variation'], (int) $c['min_window_months']);
        });

        // Resúmenes de tarjeta: de dónde sale el texto del PDF y qué parsers conocemos.
        $this->app->bind(PdfTextExtractor::class, fn () => new PythonPdfTextExtractor(
            config('investdash.pdf.python'), config('investdash.pdf.script'), config('investdash.pdf.timeout'),
        ));
        $this->app->bind(StatementParserRegistry::class, fn () => new StatementParserRegistry([
            new NaranjaXParser(), new VisaParser(), new MastercardParser(),
        ]));

        // Feriados: el cálculo de días hábiles depende de la interfaz; acá se decide que salgan de la base.
        $this->app->bind(HolidayProvider::class, DbHolidayProvider::class);
        $this->app->bind(IncomeParams::class, fn () => IncomeParams::fromConfig());

        // Inflación: la ventana y los umbrales viven en la config, no en el código.
        $this->app->bind(TrendEstimator::class, fn () => new TrendEstimator(
            config('investdash.inflation.window_months'), config('investdash.inflation.max_plausible_monthly'),
        ));
        $this->app->bind(InflationService::class, fn ($app) => new InflationService(
            $app->make(\App\Services\Inflation\CategorySeriesQuery::class), $app->make(TrendEstimator::class),
            config('investdash.inflation.exclude_categories'),
        ));

        // Cotización: la interfaz se resuelve a dolarapi.com; en los tests se reemplaza por un doble.
        $this->app->bind(FxRateFetcher::class, fn () => new DolarApiFetcher(config('investdash.fx.official_url'), config('investdash.fx.timeout'), config('investdash.fx.ca_bundle')));

        // El resolver depende de las reglas que haya EN ESTE MOMENTO: se construye por pedido, no se comparte.
        $this->app->bind(KindResolver::class, fn () => KindResolver::fromDatabase());
    }

    public function boot(): void
    {
        //
    }
}
