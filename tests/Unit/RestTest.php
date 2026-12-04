<?php

declare(strict_types=1);

namespace IndianOpinion\MetaWriter\Tests\Unit;

use IndianOpinion\MetaWriter\Api;
use IndianOpinion\MetaWriter\Exception\CallFailedException;
use IndianOpinion\MetaWriter\Exception\CreditExhaustedException;
use IndianOpinion\MetaWriter\Exception\StorageException;
use IndianOpinion\MetaWriter\Outcome;
use IndianOpinion\MetaWriter\Reason;
use IndianOpinion\MetaWriter\Rest\RestController;
use IndianOpinion\MetaWriter\Tests\Support\TestCase;

/**
 * HTTP statuses of the REST routes, read from the response WordPress would
 * send: the controller's return value through rest_ensure_response(), which
 * answers 500 for a WP_Error without a status.
 */
final class RestTest extends TestCase
{
    /** @param array<string, mixed> $params */
    private function generate(int $postId, array $params = []): \WP_REST_Response
    {
        $request = new \WP_REST_Request('POST', '/meta-writer/v1/posts/' . $postId . '/generate');
        $request->set_param('id', $postId);
        $request->set_param('regenerate', false);
        foreach ($params as $key => $value) {
            $request->set_param($key, $value);
        }

        return rest_ensure_response((new RestController($this->c))->generate($request));
    }

    /** @return array<string, mixed> */
    private static function errorBody(\WP_REST_Response $response): array
    {
        $body = $response->get_data();
        self::assertIsArray($body);

        return $body;
    }

    public function testGeneratedSuggestionIs201(): void
    {
        $this->post(1);
        $response = $this->generate(1);
        $this->assertSame(201, $response->get_status());
    }

    public function testPostWithTooLittleContentIs422NotAServerError(): void
    {
        $this->post(1, ['post_content' => '<p>Short note with only a few words.</p>']);
        $response = $this->generate(1);
        $body = self::errorBody($response);
        $this->assertSame(422, $response->get_status());
        $this->assertSame('meta_writer_skipped', $body['code']);
        $this->assertSame(Reason::TOO_LITTLE_CONTENT, $body['data']['reason']);
        $this->assertCount(0, $this->caller->calls);
    }

    public function testPendingSuggestionWithoutRegenerateIs422(): void
    {
        $this->post(1);
        $this->suggestFor(1);
        $response = $this->generate(1);
        $this->assertSame(422, $response->get_status());
        $this->assertSame(Reason::PENDING_EXISTS, self::errorBody($response)['data']['reason']);
    }

    public function testSuggestionThatCannotBeReadBackIs500(): void
    {
        $this->post(1);
        $this->store->loseReads = true;
        $response = $this->generate(1);
        $this->assertSame(500, $response->get_status());
        $this->assertSame('meta_writer_storage', self::errorBody($response)['code']);
        $this->assertSame(500, self::errorBody($response)['data']['status'], 'the status is set on purpose, not left to the fallback');
    }

    public function testFailedModelCallIs502(): void
    {
        $this->post(1);
        $this->caller->queue = [new CallFailedException('upstream 500', 'ServerErrorException'), new CallFailedException('upstream 500', 'ServerErrorException')];
        $this->assertSame(502, $this->generate(1)->get_status());
    }

    public function testKillSwitchAndCreditExhaustionAre503(): void
    {
        $this->post(1);
        $this->post(2);
        $this->caller->queue = [new CreditExhaustedException('out of credit')];
        $response = $this->generate(2);
        $this->assertSame(503, $response->get_status());
        $this->assertSame('meta_writer_credit_exhausted', self::errorBody($response)['code']);

        $this->c->kill->set(true, 't');
        $this->assertSame(503, $this->generate(1)->get_status());
    }

    /**
     * outcomeToResult() is shared by REST and the PHP API. Every error it can
     * return carries a status, including branches REST does not reach today.
     */
    public function testEveryOutcomeErrorCarriesAStatus(): void
    {
        $expected = [
            Outcome::GENERATED => 500, // no suggestion attached: could not be read back
            Outcome::PLANNED => 200,
            Outcome::QUEUED => 202,
            Outcome::SKIPPED => 422,
            Outcome::FAILED => 502,
            Outcome::STOPPED => 503,
        ];
        foreach ($expected as $kind => $status) {
            $result = Api::outcomeToResult(new Outcome($kind, 1, Reason::DISABLED));
            $this->assertInstanceOf(\WP_Error::class, $result, $kind);
            $data = $result->get_error_data();
            $this->assertIsArray($data, $kind);
            $this->assertSame($status, $data['status'] ?? null, $kind);
        }
    }

    /** Exception codes that used to fall through to 400. */
    public function testServerSideExceptionsAreNotReportedAsBadRequests(): void
    {
        $cases = [
            500 => new StorageException('lost', 'insert'),
            502 => new CallFailedException('upstream 500', 'ServerErrorException'),
            503 => new CreditExhaustedException('out of credit'),
        ];
        foreach ($cases as $status => $e) {
            $data = Api::toError($e)->get_error_data();
            $this->assertIsArray($data);
            $this->assertSame($status, $data['status'], $e->errorCode());
        }
    }
}
