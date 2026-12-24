<?php

declare(strict_types=1);

namespace WebhookProof\Delivery;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Routing\Route;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use WebhookProof\Exceptions\SimulatedFailure;
use WebhookProof\Sandbox\Sandbox;

/**
 * Sends a request through the whole application, inside this process:
 * middleware, signature check, controller, listeners and jobs.
 */
final readonly class Courier
{
    public function __construct(
        private Application $app,
        private DatabaseManager $databases,
        private QueryWatcher $watcher,
        private Sandbox $sandbox,
    ) {}

    public function deliver(
        Request $request,
        Connection $connection,
        ?int $failBeforeWrite = null,
        ?MeetingPoint $meetingPoint = null,
    ): Outcome {
        $openTransactions = $connection->transactionLevel();
        $status = 0;
        $error = null;

        foreach ($this->databases->getConnections() as $open) {
            $this->watcher->watch($open);
        }

        $terminatingCallbacks = $this->terminatingCallbacks();
        $this->app->forgetScopedInstances();
        $this->sandbox->forgetSession();
        $this->sandbox->takeStripeWrites();
        $this->sandbox->takeBlockedCalls();
        $this->watcher->startDelivery($failBeforeWrite, $meetingPoint);
        $httpRequest = $this->httpRequest($request);
        $bufferLevel = ob_get_level();

        // The function drops the text also when the handler itself closes the buffer.
        ob_start(fn (): string => '');

        try {
            $kernel = $this->app->make(Kernel::class);
            $response = $kernel->handle($httpRequest);
            $status = $response->getStatusCode();
            $error = $this->exceptionOf($response);

            // Jobs sent with dispatchAfterResponse() and defer() run here, after the 2xx was sent.
            $kernel->terminate($httpRequest, $response);
        } catch (Throwable $exception) {
            $status = $status === 0 ? 500 : $status;
            $error = $exception;
        } finally {
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }

            $this->watcher->stopDelivery();
            $meetingPoint?->finish();
            $this->setTerminatingCallbacks($terminatingCallbacks);
            $this->forgetController($httpRequest);
        }

        // A real server closes the connection after a crash, which cancels open transactions.
        if ($connection->transactionLevel() > $openTransactions) {
            $connection->rollBack($openTransactions);
        }

        return new Outcome(
            status: $status,
            error: $error === null || $error instanceof SimulatedFailure ? null : $this->describe($error),
            writes: $this->watcher->writes(),
            foreignWrites: $this->watcher->takeForeignWrites(),
            stripeWrites: $this->sandbox->takeStripeWrites(),
            blockedCalls: $this->sandbox->takeBlockedCalls(),
            failureInjected: $this->watcher->failureInjected(),
            failureInQueuedJob: $this->watcher->failureInQueuedJob(),
            refusal: $this->watcher->refusal() ?? $this->unseenConnection(),
            queryCount: $this->watcher->queryCount(),
        );
    }

    /**
     * A route keeps its controller object. In a real server every request gets
     * a new one, so values kept in its properties must not reach the next delivery.
     */
    private function forgetController(HttpRequest $request): void
    {
        $route = $request->route();

        if ($route instanceof Route) {
            $route->flushController();
        }
    }

    /**
     * New connections announce themselves with an event. Event::fake() hides it.
     */
    private function unseenConnection(): ?string
    {
        foreach ($this->databases->getConnections() as $name => $open) {
            if (! $this->watcher->isWatched($open)) {
                return "The connection \"{$name}\" was opened unseen, so its database was not checked. Do not use Event::fake() here.";
            }
        }

        return null;
    }

    /**
     * Laravel expects one request per process and never clears this list. If
     * it were kept, a job sent with dispatchAfterResponse() would run again
     * after every later request and look like a bug of the handler.
     *
     * @return array<array-key, mixed>
     */
    private function terminatingCallbacks(): array
    {
        /** @var array<array-key, mixed> */
        return $this->terminatingCallbacksProperty()->getValue($this->app);
    }

    /**
     * @param  array<array-key, mixed>  $callbacks
     */
    private function setTerminatingCallbacks(array $callbacks): void
    {
        $this->terminatingCallbacksProperty()->setValue($this->app, $callbacks);
    }

    private function terminatingCallbacksProperty(): ReflectionProperty
    {
        return new ReflectionProperty(\Illuminate\Foundation\Application::class, 'terminatingCallbacks');
    }

    private function httpRequest(Request $request): HttpRequest
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1'];

        foreach ($request->headers as $name => $value) {
            $name = strtoupper(str_replace('-', '_', $name));
            $server[$name === 'CONTENT_TYPE' ? $name : "HTTP_{$name}"] = $value;
        }

        return HttpRequest::create($request->path, 'POST', server: $server, content: $request->body);
    }

    private function exceptionOf(Response $response): ?Throwable
    {
        $exception = property_exists($response, 'exception') ? $response->exception : null;

        return $exception instanceof Throwable ? $exception : null;
    }

    private function describe(Throwable $error): string
    {
        $message = rtrim(trim((string) strtok($error->getMessage(), "\n")), '.');

        return class_basename($error).($message === '' ? '' : ": {$message}");
    }
}
