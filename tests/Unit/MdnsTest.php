<?php

namespace Tests\Unit;

use App\Services\Mdns;
use PHPUnit\Framework\TestCase;

/** Paquets mDNS : lecture des questions, réponse « A », paquets mal formés. */
class MdnsTest extends TestCase
{
    /** Requête mDNS pour $name (type A par défaut), comme l'enverrait un résolveur. */
    private function query(string $name, int $type = 1, int $class = 1, int $id = 0): string
    {
        return pack('nnnnnn', $id, 0x0000, 1, 0, 0, 0).Mdns::encodeName($name).pack('nn', $type, $class);
    }

    public function test_a_question_for_a_local_name_is_read(): void
    {
        $q = Mdns::questions($this->query('qcm.local'));
        $this->assertCount(1, $q);
        $this->assertSame('qcm.local', $q[0]['name']);
        $this->assertSame([1, 1, false], [$q[0]['type'], $q[0]['class'], $q[0]['unicast']]);
        $this->assertTrue(Mdns::wants($q, 'qcm.local'));
    }

    public function test_the_unicast_bit_and_the_name_case_are_handled(): void
    {
        $q = Mdns::questions($this->query('QCM.Local', 1, 0x8001));
        $this->assertTrue($q[0]['unicast']);
        $this->assertSame(1, $q[0]['class']);
        $this->assertTrue(Mdns::wants($q, 'qcm.local'), 'insensible à la casse');
    }

    public function test_only_a_and_any_questions_for_our_name_are_wanted(): void
    {
        $this->assertTrue(Mdns::wants(Mdns::questions($this->query('qcm.local', 255)), 'qcm.local'));
        $this->assertFalse(Mdns::wants(Mdns::questions($this->query('qcm.local', 28)), 'qcm.local'), 'AAAA : pas de réponse (IPv4 seulement)');
        $this->assertFalse(Mdns::wants(Mdns::questions($this->query('autre.local')), 'qcm.local'));
        $this->assertFalse(Mdns::wants(Mdns::questions($this->query('qcm.local', 1, 3)), 'qcm.local'), 'classe non IN');
    }

    public function test_the_answer_is_a_valid_multicast_response(): void
    {
        $r = Mdns::answer('qcm.local', '192.168.1.4', 120);
        $h = unpack('nid/nflags/nqd/nan/nns/nar', $r);
        $this->assertSame([0, 0x8400, 0, 1, 0, 0], array_values($h));

        $name = Mdns::encodeName('qcm.local');
        $this->assertSame($name, substr($r, 12, strlen($name)));
        $rr = unpack('ntype/nclass/Nttl/nlen', substr($r, 12 + strlen($name), 10));
        $this->assertSame([1, 0x8001, 120, 4], array_values($rr));
        $this->assertSame('192.168.1.4', inet_ntop(substr($r, -4)));
    }

    public function test_a_legacy_unicast_answer_echoes_the_id_and_the_question(): void
    {
        $pkt = $this->query('qcm.local', 1, 1, 0x1234);
        $q = Mdns::questions($pkt)[0];
        $r = Mdns::answer('qcm.local', '10.0.0.7', 10, ['id' => 0x1234, 'raw' => $q['raw']]);

        $h = unpack('nid/nflags/nqd/nan', $r);
        $this->assertSame([0x1234, 0x8400, 1, 1], array_values($h));
        $this->assertStringContainsString($q['raw'], $r);
        $this->assertSame('10.0.0.7', inet_ntop(substr($r, -4)));
    }

    public function test_responses_and_garbage_are_ignored_without_errors(): void
    {
        $this->assertSame([], Mdns::questions(''));
        $this->assertSame([], Mdns::questions('abc'));
        $this->assertSame([], Mdns::questions(Mdns::answer('qcm.local', '1.2.3.4')), 'une réponse n\'est pas une requête');
        $this->assertSame([], Mdns::questions(pack('nnnnnn', 0, 0, 0, 0, 0, 0)), 'aucune question');
        $this->assertSame([], Mdns::questions(pack('nnnnnn', 0, 0, 500, 0, 0, 0)), 'nombre de questions invraisemblable');
        // nom tronqué, étiquette trop longue, boucle de pointeurs
        $this->assertSame([], Mdns::questions(pack('nnnnnn', 0, 0, 1, 0, 0, 0)."\x05qcm"));
        $this->assertSame([], Mdns::questions(pack('nnnnnn', 0, 0, 1, 0, 0, 0)."\x40".str_repeat('a', 64)."\0\0\x01\0\x01"));
        $this->assertSame([], Mdns::questions(pack('nnnnnn', 0, 0, 1, 0, 0, 0)."\xC0\x0C\0\x01\0\x01"));
        for ($i = 0; $i < 200; $i++) {   // du bruit aléatoire ne doit jamais lever d'exception
            Mdns::questions(random_bytes(random_int(1, 80)));
        }
        $this->assertTrue(true);
    }

    public function test_an_invalid_address_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Mdns::answer('qcm.local', 'pas-une-ip');
    }

    public function test_compressed_names_are_followed(): void
    {
        // 2e question = pointeur vers le nom de la 1re (octet 12)
        $pkt = pack('nnnnnn', 0, 0, 2, 0, 0, 0).Mdns::encodeName('qcm.local').pack('nn', 1, 1)."\xC0\x0C".pack('nn', 255, 1);
        $q = Mdns::questions($pkt);
        $this->assertCount(2, $q);
        $this->assertSame(['qcm.local', 'qcm.local'], array_column($q, 'name'));
        $this->assertSame(255, $q[1]['type']);
    }
}
