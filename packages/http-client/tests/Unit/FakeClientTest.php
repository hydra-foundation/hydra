<?php

declare(strict_types=1);

namespace Hydra\HttpClient\Tests\Unit;

use Hydra\HttpClient\NetworkException;
use Hydra\HttpClient\Testing\FakeClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;

#[CoversClass(FakeClient::class)]
final class FakeClientTest extends TestCase
{
    private Psr17Factory $factory;

    private FakeClient $fake;

    protected function setUp(): void
    {
        $this->factory = new Psr17Factory;
        $this->fake = new FakeClient($this->factory, $this->factory);
    }

    public function test_it_answers_in_order_and_keeps_what_it_was_sent(): void
    {
        $this->fake->respondJson(['ok' => true])->respond(404, 'gone', ['X-A' => 'b'])->failNext();

        $first = $this->fake->sendRequest($this->factory->createRequest('GET', 'https://a.test/1'));
        $this->assertSame('{"ok":true}', (string) $first->getBody());
        $this->assertSame('application/json', $first->getHeaderLine('Content-Type'));

        $second = $this->fake->sendRequest($this->factory->createRequest('GET', 'https://a.test/2'));
        $this->assertSame([404, 'gone', 'b'], [$second->getStatusCode(), (string) $second->getBody(), $second->getHeaderLine('X-A')]);

        try {
            $this->fake->sendRequest($this->factory->createRequest('GET', 'https://a.test/3'));
            $this->fail('expected the scripted failure');
        } catch (NetworkException $e) {
            $this->assertSame('/3', $e->getRequest()->getUri()->getPath());
        }

        $this->fake->assertSentCount(3);
        $this->fake->assertScriptUsed();
        $this->assertSame('/2', $this->fake->sent()[1]->getUri()->getPath());
    }

    public function test_a_given_exception_is_thrown_as_is(): void
    {
        $request = $this->factory->createRequest('GET', 'https://a.test/');
        $given = new NetworkException($request, 'mine');
        $this->fake->failNext($given);

        try {
            $this->fake->sendRequest($request);
            $this->fail('expected the exception');
        } catch (ClientExceptionInterface $e) {
            $this->assertSame($given, $e);
        }
    }

    public function test_a_request_with_no_answer_left_names_its_url(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('GET https://a.test/unscripted');

        $this->fake->sendRequest($this->factory->createRequest('GET', 'https://a.test/unscripted'));
    }

    public function test_an_unused_answer_fails_assert_script_used(): void
    {
        $this->fake->respond();

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('1 answer(s) nobody asked for');

        $this->fake->assertScriptUsed();
    }
}
