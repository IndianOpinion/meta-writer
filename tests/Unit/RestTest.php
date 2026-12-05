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

    /**
     * Through the registered route, as WordPress dispatches it: permission
     * callback first, then the handler, then rest_ensure_response().
     *
     * @param array<string, mixed> $params
     */
    private function dispatch(string $method, string $route, array $params = []): \WP_REST_Response
    {
        (new RestController($this->c))->routes();
        $request = new \WP_REST_Request($method, '/meta-writer/v1' . $route);
        foreach ($params as $key => $value) {
            $request->set_param($key, $value);
        }

        return rest_do_request($request);
    }

    public function testGenerateThroughTheRouteIs201(): void
    {
        $this->post(1);
        $this->assertSame(201, $this->dispatch('POST', '/posts/1/generate')->get_status());
    }

    /**
     * Found on WordPress 7.1.5: an editor asking to generate for a post that
     * does not exist got 403 rest_forbidden, because edit_post is false for a
     * missing post and the permission callback ran before the handler.
     */
    public function testGenerateForAMissingPostIs404ForAnEditor(): void
    {
        $response = $this->dispatch('POST', '/posts/999999/generate');
        $body = self::errorBody($response);
        $this->assertSame(404, $response->get_status());
        $this->assertSame('meta_writer_post_missing', $body['code']);
        $this->assertCount(0, $this->caller->calls);
    }

    public function testRevertForAMissingPostIs404ForAnEditor(): void
    {
        $response = $this->dispatch('POST', '/posts/999999/revert', ['field' => 'title']);
        $this->assertSame(404, $response->get_status());
        $this->assertSame('meta_writer_post_missing', self::errorBody($response)['code']);
    }

    /**
     * The 404 must not reveal posts the caller cannot see: a post the caller
     * cannot read answers exactly like a missing one. A post the caller can
     * read but not edit is 403, which tells them nothing they could not see.
     */
    public function testAPostTheCallerCannotSeeAnswersLikeAMissingOne(): void
    {
        $this->settings(['allow_authors' => true]);
        \WpState::$user = self::AUTHOR;
        $this->post(5, ['post_status' => 'draft', 'post_author' => self::EDITOR]);
        $this->post(6, ['post_status' => 'publish', 'post_author' => self::EDITOR]);

        $missing = $this->dispatch('POST', '/posts/999999/generate');
        $hidden = $this->dispatch('POST', '/posts/5/generate');
        $this->assertSame(404, $missing->get_status());
        $this->assertSame($missing->get_status(), $hidden->get_status());
        $this->assertSame($missing->get_data(), $hidden->get_data(), 'same body for a hidden draft and a missing post');
        $this->assertSame(404, $this->dispatch('POST', '/posts/5/revert', ['field' => 'title'])->get_status());

        $visible = $this->dispatch('POST', '/posts/6/generate');
        $this->assertSame(403, $visible->get_status());
        $this->assertSame('rest_forbidden', self::errorBody($visible)['code']);
        $this->assertCount(0, $this->caller->calls);
    }

    /** Without the capability itself, the answer is the same whether the post exists or not. */
    public function testCallerWithoutTheCapabilityNeverLearnsWhetherAPostExists(): void
    {
        $this->post(1);
        \WpState::$caps[9] = ['read'];
        \WpState::$user = 9;
        $missing = $this->dispatch('POST', '/posts/999999/generate');
        $existing = $this->dispatch('POST', '/posts/1/generate');
        $this->assertSame(403, $missing->get_status());
        $this->assertSame($missing->get_data(), $existing->get_data());

        \WpState::$user = 0;
        $this->assertSame(401, $this->dispatch('POST', '/posts/999999/generate')->get_status());
        $this->assertSame(401, $this->dispatch('POST', '/posts/1/generate')->get_status());
    }

    /** As the README says: a missing suggestion is 404 on GET and 409 on accept or reject. */
    public function testMissingSuggestionIs404OnGetAnd409OnAcceptOrReject(): void
    {
        $get = $this->dispatch('GET', '/suggestions/999999');
        $this->assertSame(404, $get->get_status());
        foreach (['accept', 'reject'] as $action) {
            $response = $this->dispatch('POST', '/suggestions/999999/' . $action);
            $body = self::errorBody($response);
            $this->assertSame(409, $response->get_status(), $action);
            $this->assertSame('meta_writer_not_pending', $body['code'], $action);
            $this->assertSame('missing', $body['data']['reason'], $action);
        }
    }

    /**
     * A dry run and a queued post are WP_Error objects (the PHP API returns a
     * Suggestion or a WP_Error) but not failures, so they carry 2xx statuses.
     * REST does not produce them; anything that sends one gets an error-shaped
     * body with a 2xx status, so the client must read `code`.
     */
    public function testDryRunAndQueuedAreErrorShapedWith2xxStatuses(): void
    {
        foreach ([Outcome::PLANNED => [200, 'meta_writer_dry_run'], Outcome::QUEUED => [202, 'meta_writer_queued']] as $kind => [$status, $code]) {
            $response = rest_ensure_response(Api::outcomeToResult(new Outcome($kind, 1, Reason::DISABLED)));
            $this->assertSame($status, $response->get_status(), $kind);
            $this->assertSame($code, self::errorBody($response)['code'], $kind);
        }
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
