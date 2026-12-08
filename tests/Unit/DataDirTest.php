<?php

namespace Tests\Unit;

use App\Support\DataDir;
use PHPUnit\Framework\TestCase;

/** Version portable : où sont les données (.env, base, storage) ? */
class DataDirTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'qcm-datadir-'.bin2hex(random_bytes(4));
        mkdir($this->root.DIRECTORY_SEPARATOR.'application', 0777, true);
        putenv('QCM_DATA_DIR');
    }

    protected function tearDown(): void
    {
        putenv('QCM_DATA_DIR');
        foreach (['application', 'donnees', 'qcm-laravel', ''] as $d) {
            $path = $this->root.($d !== '' ? DIRECTORY_SEPARATOR.$d : '');
            if (is_dir($path)) {
                rmdir($path);
            }
        }
        parent::tearDown();
    }

    public function test_portable_layout_puts_the_data_next_to_the_application(): void
    {
        $app = $this->root.DIRECTORY_SEPARATOR.'application';
        $this->assertNull(DataDir::resolve($app), 'sans dossier « donnees » : installation classique');

        mkdir($this->root.DIRECTORY_SEPARATOR.'donnees');
        $this->assertSame($this->root.DIRECTORY_SEPARATOR.'donnees', DataDir::resolve($app));
        $this->assertSame($this->root.DIRECTORY_SEPARATOR.'donnees'.DIRECTORY_SEPARATOR.'database.sqlite', DataDir::database($app));
    }

    public function test_a_classic_project_folder_is_left_alone_even_next_to_a_donnees_folder(): void
    {
        mkdir($this->root.DIRECTORY_SEPARATOR.'donnees');
        mkdir($this->root.DIRECTORY_SEPARATOR.'qcm-laravel');
        $project = $this->root.DIRECTORY_SEPARATOR.'qcm-laravel';

        $this->assertNull(DataDir::resolve($project), 'seul un dossier nommé « application » est une version portable');
        $this->assertSame($project.DIRECTORY_SEPARATOR.'database'.DIRECTORY_SEPARATOR.'database.sqlite', DataDir::database($project));
    }

    public function test_the_environment_variable_wins(): void
    {
        $this->assertSame('D:\\QCM\\donnees', DataDir::resolve('C:\\autre\\projet', 'D:\\QCM\\donnees\\'));
        putenv('QCM_DATA_DIR=E:/qcm/donnees/');
        $this->assertSame('E:/qcm/donnees', DataDir::resolve($this->root.DIRECTORY_SEPARATOR.'application'));
    }
}
