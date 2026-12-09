<?php declare(strict_types=1);

namespace Fastmon\Collector\ServerTiming;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\ResetInterface;

/**
 * What the storefront controller observed, carried to where the header is written.
 *
 * ## Why this is a service and not a request attribute
 *
 * Because the two ends do not share a Request. Shopware's HTTP cache forwards to the
 * inner kernel through Symfony's `SubRequestHandler`, which hands it a *duplicate*: the
 * request the controller sees is a different object from the one `HttpCacheKernel` still
 * holds when it dispatches `BeforeSendResponseEvent`. Anything written onto the inner
 * request is simply gone by then - silently, which is how it was found: the header came
 * out complete except for the two entries that came from inside.
 *
 * The cache verdict escapes that trap because `CacheStore` is called with the *outer*
 * request, which is why it works as an attribute and this does not.
 *
 * A plain service crosses the boundary because both kernels run in the same process.
 * `reset()` is what keeps that honest in a long-running one: without it a request that
 * renders nothing would report the previous request's numbers.
 *
 * ## One page, many renders
 *
 * A storefront page dispatches `StorefrontRenderEvent` several times: the page template,
 * then every pagelet it pulls in - `frontend.header`, `frontend.footer` and whatever a
 * theme adds. Those arrive as separate passes through the inner kernel, because Symfony's
 * HTTP cache forwards ESI fragments as main requests, so per-request state is no defence
 * against them: it is torn down and rebuilt between the page and its own footer.
 *
 * What separates them is that only a page route maps to a page type. So the first pass
 * that produces one owns the request, and everything after it is ignored - which is also
 * what keeps the render time from being the footer's.
 *
 * ## Across the full page cache
 *
 * On a cache hit no controller runs, so nothing would be observed at all. The page type
 * and the login state are facts about the stored page rather than about the request
 * that rendered it, so they travel inside the cached copy: `stashOn()` writes them as
 * internal response headers before Shopware stores the page, `restoreFrom()` reads
 * them back on the hit and strips them from every response, hit or miss, so a
 * visitor never receives them. Shopware's own `sw-cache-tags` takes the same route.
 *
 * The login state can be carried because Shopware keys the cache by it: a page rendered
 * for a logged-in customer is only served to logged-in customers. The render time is
 * not carried, because nothing was rendered for the request that gets the copy.
 */
final class RequestInsights implements ResetInterface
{
    /** Internal response header carrying the page type inside the cached copy. */
    public const PAGE_TYPE_HEADER = 'fastmon-collector-page-type';

    /** Internal response header carrying the login state inside the cached copy. */
    public const LOGGED_IN_HEADER = 'fastmon-collector-logged-in';

    /** The longest page type the collector keeps, see its `fm-pagetype` handling. */
    private const PAGE_TYPE_MAX_LENGTH = 32;

    /** Wall time spent rendering the template, in milliseconds. */
    private ?float $renderMilliseconds = null;

    /** The fastmon page type of the dispatched route. */
    private ?string $pageType = null;

    /** Whether a customer was authenticated - a guest checkout is not a login. */
    private ?bool $loggedIn = null;

    /** microtime(true) when the page template started rendering; 0 when none has. */
    private float $renderStart = 0.0;

    /**
     * Claim this request for a page. Ignored once a page already claimed it, which is
     * what keeps a pagelet from overwriting the page that contains it.
     *
     * @return bool whether this call took ownership
     */
    public function beginPage(string $pageType, bool $loggedIn): bool
    {
        if ($this->pageType !== null) {
            return false;
        }

        $this->pageType = $pageType;
        $this->loggedIn = $loggedIn;
        $this->renderStart = microtime(true);

        return true;
    }

    /**
     * Close the render measurement. Only the first call counts, for the same reason
     * `beginPage()` only accepts the first page.
     *
     * @return bool whether this call closed it, which makes its response the page's own
     */
    public function endRender(): bool
    {
        if ($this->renderStart > 0.0 && $this->renderMilliseconds === null) {
            $this->renderMilliseconds = (microtime(true) - $this->renderStart) * 1000;

            return true;
        }

        return false;
    }

    /**
     * Write the page type and login state into the page's response, so the copy the
     * full page cache stores carries them to every later hit.
     */
    public function stashOn(Response $response): void
    {
        if ($this->pageType === null) {
            return;
        }

        $response->headers->set(self::PAGE_TYPE_HEADER, $this->pageType);

        if ($this->loggedIn !== null) {
            $response->headers->set(self::LOGGED_IN_HEADER, $this->loggedIn ? 'yes' : 'no');
        }
    }

    /**
     * Take back what `stashOn()` wrote, and strip it from the response either way.
     *
     * On a miss the page claimed the request already and the headers only go. On a hit
     * nothing claimed it, and the stored copy is the only witness of what the page was.
     * No render time comes with it, so `renderMilliseconds()` stays null on a hit.
     */
    public function restoreFrom(Response $response): void
    {
        $pageType = $response->headers->get(self::PAGE_TYPE_HEADER);
        $loggedIn = $response->headers->get(self::LOGGED_IN_HEADER);

        $response->headers->remove(self::PAGE_TYPE_HEADER);
        $response->headers->remove(self::LOGGED_IN_HEADER);

        if ($this->pageType !== null || !\is_string($pageType)) {
            return;
        }

        // Ours, but read back from a cache: a value this class would not have written
        // is dropped rather than published.
        if (preg_match('/^[a-z][a-z0-9_-]*$/', $pageType) !== 1 || \strlen($pageType) > self::PAGE_TYPE_MAX_LENGTH) {
            return;
        }

        $this->pageType = $pageType;
        $this->loggedIn = match ($loggedIn) {
            'yes' => true,
            'no' => false,
            default => null,
        };
    }

    public function renderMilliseconds(): ?float
    {
        return $this->renderMilliseconds;
    }

    public function pageType(): ?string
    {
        return $this->pageType;
    }

    public function loggedIn(): ?bool
    {
        return $this->loggedIn;
    }

    public function reset(): void
    {
        $this->renderMilliseconds = null;
        $this->pageType = null;
        $this->loggedIn = null;
        $this->renderStart = 0.0;
    }
}
