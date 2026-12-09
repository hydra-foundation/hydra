<?php

declare(strict_types=1);

namespace Hydra\Http\Tests\Unit;

use Hydra\Http\CompiledRoute;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Path compilation and matching: placeholders capture within one segment,
 * literal regex characters in a path stay literal, and captured values are
 * url-decoded.
 */
#[CoversClass(CompiledRoute::class)]
final class CompiledRouteTest extends TestCase
{
    private function route(string $path): CompiledRoute
    {
        return new CompiledRoute('GET', $path, fn () => null);
    }

    public function test_static_path_matches_with_no_params(): void
    {
        $this->assertSame([], $this->route('/health')->matchPath('/health'));
    }

    public function test_static_path_does_not_match_different_path(): void
    {
        $this->assertNull($this->route('/health')->matchPath('/status'));
    }

    public function test_single_param_is_extracted(): void
    {
        $this->assertSame(['id' => '42'], $this->route('/users/{id}')->matchPath('/users/42'));
    }

    public function test_multiple_params_are_extracted(): void
    {
        $this->assertSame(
            ['post' => '7', 'comment' => '3'],
            $this->route('/posts/{post}/comments/{comment}')->matchPath('/posts/7/comments/3')
        );
    }

    public function test_param_does_not_match_across_a_slash(): void
    {
        // A single {id} segment must not swallow an extra path segment.
        $this->assertNull($this->route('/users/{id}')->matchPath('/users/42/edit'));
    }

    public function test_param_value_is_url_decoded(): void
    {
        $this->assertSame(['name' => 'john doe'], $this->route('/users/{name}')->matchPath('/users/john%20doe'));
    }

    public function test_literal_regex_characters_are_escaped(): void
    {
        $route = $this->route('/a.b/{id}');

        // The dot is a literal, not "any character".
        $this->assertSame(['id' => '5'], $route->matchPath('/a.b/5'));
        $this->assertNull($route->matchPath('/aXb/5'));
    }

    public function test_duplicate_param_names_are_rejected_at_construction(): void
    {
        // Two groups with the same name would otherwise make PCRE warn and
        // silently never match on every request. Fail fast at registration.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('declares parameter {id} more than once');

        $this->route('/a/{id}/b/{id}');
    }

    public function test_a_pattern_limits_what_a_param_matches(): void
    {
        $route = $this->route('/album/{hash:[0-9a-f]{32}}');

        $this->assertSame(['hash' => md5('x')], $route->matchPath('/album/' . md5('x')));
        $this->assertNull($route->matchPath('/album/' . strtoupper(md5('x'))));
        $this->assertNull($route->matchPath('/album/short'));
        $this->assertNull($route->matchPath('/album/' . md5('x') . 'f'));
    }

    public function test_a_pattern_never_reaches_into_the_next_segment(): void
    {
        $route = $this->route('/files/{rest:.+}');

        $this->assertSame(['rest' => 'a.txt'], $route->matchPath('/files/a.txt'));
        $this->assertNull($route->matchPath('/files/a/b.txt'));
    }

    public function test_patterned_and_plain_params_sit_side_by_side(): void
    {
        $route = $this->route('/posts/{id:\d+}/{slug}');

        $this->assertSame(['id' => '7', 'slug' => 'hello'], $route->matchPath('/posts/7/hello'));
        $this->assertNull($route->matchPath('/posts/seven/hello'));
    }

    public function test_an_alternation_is_held_to_the_whole_param(): void
    {
        // Grouped, so the anchors bind both branches: not "^a" or "b$".
        $route = $this->route('/kind/{kind:album|artist}');

        $this->assertSame(['kind' => 'artist'], $route->matchPath('/kind/artist'));
        $this->assertNull($route->matchPath('/kind/albums'));
        $this->assertNull($route->matchPath('/kind/xartist'));
    }

    public function test_a_pattern_sees_the_segment_as_sent(): void
    {
        $route = $this->route('/users/{name:[a-z%0-9]+}');

        // Checked before decoding, handed over after.
        $this->assertSame(['name' => 'john doe'], $route->matchPath('/users/john%20doe'));
        $this->assertNull($this->route('/users/{name:[a-z ]+}')->matchPath('/users/john%20doe'));
    }

    public function test_a_hash_sign_in_a_pattern_does_not_end_the_regex(): void
    {
        $this->assertSame(['x' => 'a'], $this->route('/x/{x:a#?}')->matchPath('/x/a'));
        $this->assertSame(['x' => 'a'], $this->route('/x/{x:a\#?}')->matchPath('/x/a'));
    }

    public function test_the_template_leaves_the_patterns_out(): void
    {
        $this->assertSame('/album/{hash}/track/{n}', $this->route('/album/{hash:[0-9a-f]{32}}/track/{n:\d+}')->template);
        $this->assertSame('/users/{id}', $this->route('/users/{id}')->template);
    }

    public function test_a_pattern_pcre_refuses_is_rejected_at_construction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('gives {id} a pattern PCRE refuses');

        $this->route('/a/{id:[0-9}');
    }

    public function test_an_unclosed_placeholder_is_rejected_at_construction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('never closed');

        $this->route('/a/{id');
    }

    public function test_a_placeholder_without_a_name_is_rejected_at_construction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('write {name} or {name:pattern}');

        $this->route('/a/{:\d+}');
    }
}
