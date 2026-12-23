<?php

declare(strict_types=1);

namespace Workbench\App\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Workbench\App\Support\PaymentRecorder;

/**
 * A webhook of an invented service, signed with a shared key.
 */
final class PlainHandler
{
    public const string TEST_KEY = 'plain-test-key';

    public function __invoke(Request $request): Response
    {
        $signature = hash_hmac('sha256', $request->getContent(), self::TEST_KEY);
        abort_unless(hash_equals($signature, (string) $request->header('X-Signature')), 403);

        PaymentRecorder::paid($request->string('invoice')->toString(), $request->integer('amount'));

        return response()->noContent();
    }
}
