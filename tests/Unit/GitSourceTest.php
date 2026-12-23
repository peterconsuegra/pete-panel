<?php

namespace Tests\Unit;

use App\Services\GitSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GitSourceTest extends TestCase
{
    public static function goodUrls(): array
    {
        return array_map(fn ($url) => [$url], [
            'https://github.com/laravel/laravel.git',
            'https://github.com/laravel/laravel',
            'https://git.example.com:8443/team/sub/app.git',
            'https://user@bitbucket.org/team/app.git',
            'https://x-token-auth:ATCTT3xFf-_=1A2B@bitbucket.org/team/app.git',
            'https://oauth2:glpat-abc_123.xyz@gitlab.com/team/app.git',
            'https://user:p%40ss@git.example.com/~me/app.git',
            'git@github.com:laravel/laravel.git',
            'git@bitbucket.org:team/my.app.git',
            'ssh://git@github.com/laravel/laravel.git',
            'ssh://git@git.example.com:2222/team/app.git',
        ]);
    }

    #[DataProvider('goodUrls')]
    public function test_usual_repository_urls_are_accepted(string $url): void
    {
        $this->assertTrue(GitSource::isValidUrl($url));
    }

    public function test_usual_branches_and_tags_are_accepted(): void
    {
        foreach (['main', 'master', '11.x', 'v1.2.3', 'feature/new-login', 'release_2026', 'fix#12', 'user@topic', 'a+b'] as $branch) {
            $this->assertTrue(GitSource::isValidBranch($branch), $branch);
        }
    }

    public function test_a_login_is_split_from_the_url(): void
    {
        $this->assertSame([
            'url'      => 'https://git.example.com:8443/team/app.git',
            'host'     => 'git.example.com:8443',
            'username' => 'me',
            'password' => 'p@ss:1',
        ], GitSource::withoutLogin('https://me:p%40ss%3A1@git.example.com:8443/team/app.git'));

        $this->assertSame('', GitSource::withoutLogin('https://github.com/a/b@c.git')['username']);
        $this->assertSame('git@github.com:a/b.git', GitSource::withoutLogin('git@github.com:a/b.git')['url']);
    }
}
