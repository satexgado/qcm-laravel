<?php

namespace Tests\Feature;

use App\Models\Survey;

/** Le module Sondages fonctionne SANS internet : aucune page, aucun gabarit ne référence un site externe. */
class SurveyOfflineTest extends SurveyTestCase
{
    private function external(string $html): array
    {
        preg_match_all('#https?://([A-Za-z0-9.\-]+)(?::\d+)?#', $html, $m);

        return array_values(array_unique(array_filter($m[0], fn ($u) => ! in_array(parse_url($u, PHP_URL_HOST), ['localhost', 'www.w3.org', 'alpinejs.dev', 'tailwindcss.com'], true)
            && ! \App\Services\NetworkInfo::isPrivate((string) parse_url($u, PHP_URL_HOST)))));   // l'adresse du PC serveur, affichée en texte, n'est pas une ressource
    }

    public function test_aucune_page_du_module_ne_charge_de_ressource_externe(): void
    {
        $live = $this->makeSurvey(['mode' => 'direct', 'qa_enabled' => true]);
        $quest = $this->makeSurvey(['title' => 'Questionnaire']);
        $tok = $this->joinAs($quest);
        $this->answerAs($quest, $tok, $this->item($quest, 3)->id, ['text' => 'Bien'])->assertOk();
        $pages = ['/s' => $this->get('/s')->getContent(), "/s/{$live->join_code}" => $this->get("/s/{$live->join_code}")->getContent()];

        $this->actingAs($this->admin());
        $this->postJson("/admin/surveys/{$live->id}/live", ['action' => 'next'])->assertOk();
        foreach (['/admin/surveys', '/admin/surveys/create', "/admin/surveys/{$quest->id}/edit", "/admin/surveys/{$quest->id}/results", "/admin/surveys/{$live->id}/pilot", "/admin/surveys/{$live->id}/screen"] as $url) {
            $pages[$url] = $this->get($url)->assertOk()->getContent();
        }
        $pages['pdf'] = view('pdf.survey', ['survey' => $quest, 'r' => \App\Services\SurveyResults::forSurvey($quest), 'title' => 'T', 'logo' => null])->render();

        foreach ($pages as $name => $html) {
            $this->assertSame([], $this->external($html), "La page « {$name} » référence une ressource externe.");
        }
    }

    public function test_le_parcours_qcm_et_l_accueil_sont_inchanges(): void
    {
        $this->get('/')->assertOk()->assertSee('Passer mon évaluation')->assertSee("S'entraîner", false)->assertSee('Rejoindre un sondage');
        $this->assertSame(0, Survey::count());
        // une évaluation complète fonctionne toujours, et un sondage n'a laissé aucune trace dans les tables du QCM
        $this->startEvaluation($this->invite()->code);
        $this->assertSame(1, \App\Models\Attempt::count());
    }

    public function test_la_page_participant_ne_donne_aucun_secret_du_formateur(): void
    {
        $s = $this->makeSurvey(['mode' => 'direct', 'qa_enabled' => true]);
        $html = $this->get("/s/{$s->join_code}")->assertOk()->getContent();

        foreach (['/admin', 'live-data', 'qa_moderation', 'state_rev', 'device_hash', 'moderate'] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
    }
}
