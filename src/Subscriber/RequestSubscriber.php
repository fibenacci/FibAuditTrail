<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Subscriber;

use Fib\AuditTrail\Service\AuditAction;
use Fib\AuditTrail\Service\AuditTrailSettings;
use Fib\AuditTrail\Service\Recording\Actor;
use Fib\AuditTrail\Service\Recording\ActorResolver;
use Fib\AuditTrail\Service\Recording\EntryRecorder;
use Fib\AuditTrail\Service\ValueMask;
use JsonException;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Shopware\Core\PlatformRequest;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Throwable;

/**
 * Records calls of recorded routes and administration logins.
 *
 * One listener on the response instead of `<route>.response` events, because the route list is a live
 * setting. Not on terminate: the request has left the stack by then, and actor and operation ID with it.
 */
final class RequestSubscriber implements EventSubscriberInterface
{
    private const LOGIN_ROUTE = 'api.oauth.token';

    private const MAX_LENGTH = 255;

    public function __construct(
        private readonly ActorResolver $actorResolver,
        private readonly AuditTrailSettings $settings,
        private readonly EntryRecorder $recorder,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Late, so the status is the one that is sent.
        return [KernelEvents::RESPONSE => ['onResponse', -2048]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        $scopes = (array) $request->attributes->get(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, []);

        if (!$event->isMainRequest() || !is_string($route) || !in_array('api', $scopes, true)) {
            return;
        }

        try {
            if ($route === self::LOGIN_ROUTE) {
                $this->recordLogin($request, $event->getResponse());

                return;
            }

            if (in_array($route, $this->settings->getRecordedRoutes(), true)) {
                $this->recordCall($route, $request, $event->getResponse());
            }
        } catch (Throwable $throwable) {
            $this->recorder->logRouteFailure($route, $throwable);
        }
    }

    private function recordCall(string $route, Request $request, Response $response): void
    {
        $context = $this->actorResolver->requestContext();
        $actor = $context === null ? null : $this->actorResolver->resolve($context);

        if ($actor === null || !$actor->selected) {
            return;
        }

        $this->recorder->recordRequest(
            AuditAction::Called,
            $route,
            [...$this->parameters($request), 'status' => $response->getStatusCode()],
            $actor,
            $this->actorResolver->operation(),
        );
    }

    /**
     * Nothing of the request body is stored, and the user of a success is read from the issued token.
     *
     * @throws JsonException
     */
    private function recordLogin(Request $request, Response $response): void
    {
        $body = $request->request->all();

        // An attempt the rate limiter rejected was never checked.
        if (!$this->settings->isLoginRecorded()
            || ($body['grant_type'] ?? null) !== 'password'
            || $response->getStatusCode() === Response::HTTP_TOO_MANY_REQUESTS
        ) {
            return;
        }

        $userId = $response->getStatusCode() === Response::HTTP_OK ? $this->tokenSubject($response) : null;

        $this->recorder->recordRequest(
            $userId === null ? AuditAction::LoginFailed : AuditAction::Login,
            self::LOGIN_ROUTE,
            $this->isConfirmation($body) ? ['confirmation' => true] : null,
            new Actor($userId, null, true),
            $this->actorResolver->operation(),
        );
    }

    /**
     * The password confirmation dialog asks for a token with its own scope. Anyone can send that scope,
     * so it only marks the entry.
     *
     * @param array<mixed> $body
     */
    private function isConfirmation(array $body): bool
    {
        $scope = $body['scope'] ?? '';

        return is_string($scope) && in_array('user-verified', explode(' ', $scope), true);
    }

    /**
     * @throws JsonException
     */
    private function tokenSubject(Response $response): ?string
    {
        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $accessToken = is_array($body) ? ($body['access_token'] ?? null) : null;

        if (!is_string($accessToken) || $accessToken === '') {
            return null;
        }

        $token = (new Parser(new JoseEncoder()))->parse($accessToken);
        $subject = $token instanceof UnencryptedToken ? $token->claims()->get('sub') : null;

        return is_string($subject) ? $subject : null;
    }

    /**
     * The path parameters. The router adds the route's own defaults, which are left out.
     *
     * @return array<mixed>
     *
     * @throws JsonException
     */
    private function parameters(Request $request): array
    {
        $parameters = array_filter(
            (array) $request->attributes->get('_route_params', []),
            static fn (int|string $name): bool => !str_starts_with((string) $name, '_') && $name !== 'auth_required',
            \ARRAY_FILTER_USE_KEY,
        );

        $truncated = false;
        $parameters = ValueMask::inArray($parameters, $this->settings->getNamesOnlyFields());

        foreach ($parameters as $name => $value) {
            if (is_string($value) && mb_strlen($value) > self::MAX_LENGTH) {
                $parameters[$name] = mb_substr($value, 0, self::MAX_LENGTH);
                $truncated = true;
            }
        }

        return $truncated ? [...$parameters, 'truncated' => true] : $parameters;
    }
}
