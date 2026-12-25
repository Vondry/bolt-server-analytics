<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Collector;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Throwable;
use TomVondracek\RequestAnalytics\Config\ConfigLoader;

/**
 * Asks Chrome not to load pages from Google's results in advance
 * (`refuse_google_prefetch`, off by default).
 *
 * Chrome loads the first results of a Google search before anybody clicks,
 * through a proxy of Google (`Sec-Purpose: prefetch;anonymous-client-ip`).
 * When the visitor then opens the page, the browser shows what it has and
 * asks the server for nothing: the visit cannot be counted. Counting the
 * prefetch instead would count results nobody opened. Of the 10 such
 * prefetches of two sites in 30 days, at least 2 were opened (the browser
 * went on to load pictures, or another page with this one as Referer), next
 * to 19 visits from Google that were counted.
 *
 * The proxy asks the site first, with `/.well-known/traffic-advice`, and
 * respects a refusal. This is Google's own way to switch it off, see
 * https://developer.chrome.com/blog/private-prefetch-proxy. The price is why
 * it is off by default: those pages open a little slower. It changes nothing
 * about pages Chrome prerenders from its address bar.
 *
 * Answered before routing; the request itself is never counted. A file of the
 * site at that address (`public/.well-known/traffic-advice`) wins: the web
 * server sends it without PHP.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: self::PRIORITY)]
final readonly class PrefetchAdviceListener
{
    /**
     * Before routing (32) and the firewall (8), after the alias redirect.
     */
    public const PRIORITY = 254;

    public const PATH = '/.well-known/traffic-advice';
    private const ADVICE = '[{"user_agent":"prefetch-proxy","disallow":true}]';

    /**
     * How long the proxy may keep the answer: so long it takes at most until
     * a change of the option works.
     */
    private const MAX_AGE = 86_400;

    public function __construct(
        private ConfigLoader $configLoader,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (! $event->isMainRequest() || $request->getPathInfo() !== self::PATH || ! $request->isMethodCacheable()) {
            return;
        }

        try {
            $config = $this->configLoader->load();
        } catch (Throwable) {
            // A broken config is reported where it is loaded next; no advice then.
            return;
        }

        if (! $config->enabled || ! $config->refuseGooglePrefetch) {
            return;
        }

        $request->attributes->set(CollectListener::NOT_COUNTED_ATTRIBUTE, true);
        $event->setResponse(new Response($request->isMethod(Request::METHOD_HEAD) ? '' : self::ADVICE, Response::HTTP_OK, [
            'Content-Type' => 'application/trafficadvice+json',
            'Cache-Control' => sprintf('public, max-age=%d', self::MAX_AGE),
            'X-Robots-Tag' => 'noindex',
        ]));
    }
}
