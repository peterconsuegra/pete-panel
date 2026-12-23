<?php

namespace Tests\Feature;

use App\Services\DockerStack;
use Illuminate\Support\Facades\Http;
use Tests\Support\PanelTestCase;

class DockerStackTest extends PanelTestCase
{
    private function stackStatus(string $apache, bool $phpRebuilt): array
    {
        $_ENV['APACHE_RELOAD_URL'] = $_SERVER['APACHE_RELOAD_URL'] = 'http://apache/internal-reload';
        config(['pete.php_image_mark' => $phpRebuilt ? __FILE__ : '/nowhere']);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response("Forbidden\n", 200, ['X-Pete-Stack' => $apache])]);

        return DockerStack::status(true);
    }

    public function test_both_containers_must_be_up_to_date(): void
    {
        $this->assertSame(DockerStack::STATE_OK, $this->stackStatus(DockerStack::REQUIRED_VERSION, true)['state']);
        $this->assertSame(DockerStack::STATE_OUTDATED, $this->stackStatus('1.3', true)['state']);
        $this->assertSame(DockerStack::STATE_OUTDATED, $this->stackStatus(DockerStack::REQUIRED_VERSION, false)['state']);
    }

    public function test_the_notice_names_the_container_that_is_behind(): void
    {
        $html = view('admin.partials.docker_stack', ['dockerStack' => $this->stackStatus(DockerStack::REQUIRED_VERSION, false)])->render();
        $this->assertStringContainsString('the PHP container still runs the previous version', $html);
        $this->assertStringContainsString('docker compose build apache php', $html);

        $html = view('admin.partials.docker_stack', ['dockerStack' => $this->stackStatus('1.3', false)])->render();
        $this->assertStringContainsString('Docker stack is version 1.3', preg_replace('/\s+/', ' ', $html));
    }
}
