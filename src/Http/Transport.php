<?php

declare(strict_types=1);

namespace Seadanse\Http;

/** Performs one HTTP exchange. Implement it to replace the built-in curl transport. */
interface Transport
{
    /**
     * Returns the answer whatever its HTTP status is.
     *
     * An implementation must not follow redirects: the request may carry the
     * API key, which no other address may see. It must not retry either; the
     * client does that.
     *
     * @throws TimeoutException when no complete answer arrived within $request->timeout seconds
     * @throws \Throwable       for any other connection failure
     */
    public function send(Request $request): Response;
}
