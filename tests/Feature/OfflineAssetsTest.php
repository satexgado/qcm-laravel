<?php

namespace Tests\Feature;

use App\Models\Attempt;
use App\Services\AttemptReport;
use App\Services\AttemptService;

/**
 * Le QCM doit fonctionner SANS internet : aucune page, aucun asset, aucune police ne doit référencer un site externe.
 */
class OfflineAssetsTest extends QcmTestCase
{
    /** Hôtes qui peuvent apparaître sans jamais être contactés (espace de noms SVG ; textes de message/licence des bibliothèques). */
    private const HARMLESS = ['www.w3.org', 'alpinejs.dev', 'tailwindcss.com'];

    /** @return array<int, string> URLs externes trouvées dans $text (hôte différent de $allowedHost et hors liste inoffensive). */
    private function externalUrls(string $text, string $allowedHost = 'localhost'): array
    {
        preg_match_all('#https?://([A-Za-z0-9.\-]+)(?::\d+)?#', $text, $m);

        return array_values(array_unique(array_filter($m[0], function ($url) use ($allowedHost) {
            $host = parse_url($url, PHP_URL_HOST);

            return $host !== $allowedHost && ! in_array($host, self::HARMLESS, true);
        })));
    }

    public function test_every_rendered_page_is_free_of_external_resources(): void
    {
        $pages = ['/' => $this->get('/')->assertOk()->getContent(), '/admin/login' => $this->get('/admin/login')->assertOk()->getContent()];

        // Parcours candidat : quiz puis résultat
        $this->startTraining();
        $attempt = Attempt::firstOrFail();
        $pages['quiz'] = $this->get(route('attempt.show', $attempt->token))->assertOk()->getContent();
        app(AttemptService::class)->submit($attempt, 'manuel');
        $pages['résultat'] = $this->get(route('attempt.result', $attempt->token))->assertOk()->getContent();

        // Espace formateur
        $this->actingAs($this->admin());
        $this->startEvaluation($this->invite()->code); // une évaluation pour remplir résultats et convocations
        $evaluation = Attempt::latest('id')->first();
        foreach (['results', 'invitations', 'stats', 'bank', 'settings'] as $name) {
            $pages["admin.$name"] = $this->get(route("admin.$name"))->assertOk()->getContent();
        }
        $pages['admin.detail'] = $this->get(route('admin.results.show', $evaluation))->assertOk()->getContent();

        // Gabarit du PDF (rendu par dompdf à partir de ce HTML)
        $pages['pdf'] = view('pdf.result', [
            'attempt' => $attempt->load('participant'), 'items' => AttemptReport::items($attempt), 'title' => 'Test', 'logo' => null,
        ])->render();

        foreach ($pages as $name => $html) {
            $this->assertSame([], $this->externalUrls($html), "La page « {$name} » référence une ressource externe.");
        }
    }

    public function test_compiled_assets_load_nothing_from_the_web(): void
    {
        $files = array_merge(glob(public_path('build/assets/*.css')) ?: [], glob(public_path('build/assets/*.js')) ?: []);
        $this->assertNotEmpty($files, "Assets compilés absents : lancez « npm run build » (une fois, avec internet).");

        foreach ($files as $file) {
            $text = file_get_contents($file);
            $this->assertSame([], $this->externalUrls($text, '__aucun__'), basename($file).' référence une ressource externe.');
            // Polices : toutes les url(...) du CSS sont relatives (auto-hébergées)
            if (str_ends_with($file, '.css')) {
                preg_match_all('#url\(\s*["\']?([^)"\']+)#', $text, $m);
                foreach ($m[1] as $u) {
                    $this->assertDoesNotMatchRegularExpression('#^(https?:)?//#', $u, basename($file)." charge « {$u} » depuis le web");
                }
            }
        }
        $this->assertNotEmpty(glob(public_path('build/assets/*.woff2')), 'Polices auto-hébergées absentes du build.');
    }

    public function test_view_sources_contain_no_external_links(): void
    {
        $dir = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views')));
        foreach ($dir as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), '.blade.php')) {
                $this->assertSame([], $this->externalUrls(file_get_contents($f->getPathname()), '__aucun__'), $f->getFilename().' contient une URL externe.');
            }
        }
    }

    public function test_the_unused_laravel_welcome_page_is_gone(): void
    {
        $this->assertFileDoesNotExist(resource_path('views/welcome.blade.php'));
    }
}
