<?php

namespace Tests\Feature;

use App\Models\Attempt;

/**
 * Les participants arrivent par l'ADRESSE IP du PC serveur (http://192.168.x.x:PORT) : liens, assets, redirections
 * et cookies ne doivent jamais dépendre d'APP_URL=localhost.
 */
class UrlTest extends QcmTestCase
{
    private const BASE = 'http://192.168.1.50:8080';

    /** Décode la configuration du quiz injectée dans la page (`quiz(JSON.parse('…'))`, échappée par @js). */
    private function quizConfig(string $page): array
    {
        $this->assertSame(1, preg_match("/JSON\.parse\('(.*?)'\)/s", $page, $m), 'Configuration du quiz introuvable dans la page.');
        $json = json_decode('"'.$m[1].'"');                // décode le littéral JS (", \\, \/)

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_links_forms_and_assets_follow_the_host_used_by_the_browser(): void
    {
        $html = $this->get(self::BASE.'/')->assertOk()->getContent();

        $this->assertStringContainsString(self::BASE.'/build/assets/', $html);      // CSS/JS Vite
        $this->assertStringContainsString('action="'.self::BASE.'/evaluation"', $html);
        $this->assertStringContainsString('action="'.self::BASE.'/entrainement"', $html);
        $this->assertStringNotContainsString('localhost', $html);
    }

    public function test_redirects_stay_on_the_same_address(): void
    {
        $r = $this->post(self::BASE.'/entrainement')->assertRedirect();
        $this->assertStringStartsWith(self::BASE.'/attempt/', $r->headers->get('Location'));

        $this->get(self::BASE.'/admin/results')->assertRedirect(self::BASE.'/admin/login');
        $this->post(self::BASE.'/admin/logout')->assertRedirect(); // pas d'erreur ; redirection vers l'accueil de CET hôte
        $this->assertStringStartsWith(self::BASE.'/', $this->post(self::BASE.'/admin/logout')->headers->get('Location'));
    }

    public function test_session_cookie_has_no_domain_and_is_not_secure(): void
    {
        $cookies = $this->get(self::BASE.'/')->headers->getCookies();
        $this->assertNotEmpty($cookies);
        foreach ($cookies as $cookie) {
            $this->assertNull($cookie->getDomain(), $cookie->getName().' ne doit pas avoir de domaine (cookie lié à l\'IP utilisée).');
            $this->assertFalse($cookie->isSecure(), $cookie->getName().' ne doit pas être « Secure » (le réseau de la salle est en HTTP).');
        }
    }

    public function test_attempt_api_urls_given_to_the_browser_use_the_same_address(): void
    {
        $this->post(self::BASE.'/entrainement');
        $token = Attempt::firstOrFail()->token;
        $cfg = $this->quizConfig($this->get(self::BASE.'/attempt/'.$token)->assertOk()->getContent());

        foreach (['answers', 'flag', 'position', 'submit', 'result'] as $endpoint) {
            $this->assertSame(self::BASE.'/attempt/'.$token.'/'.$endpoint, $cfg['urls'][$endpoint], "URL « {$endpoint} » sur un autre hôte");
        }
    }
}
