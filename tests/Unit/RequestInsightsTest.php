<?php declare(strict_types=1);

namespace Fastmon\Collector\Tests\Unit;

use Fastmon\Collector\ServerTiming\RequestInsights;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

class RequestInsightsTest extends TestCase
{
    public function testTheFirstPageOwnsTheRequest(): void
    {
        // A storefront page renders its own header and footer, and those arrive as
        // separate passes through the kernel. Letting the last one win reported the
        // footer's render time and no page type at all - the bug this guards.
        $insights = new RequestInsights();

        self::assertTrue($insights->beginPage('product', true));
        self::assertFalse($insights->beginPage('home', false), 'a second page must not take over');

        self::assertSame('product', $insights->pageType());
        self::assertTrue($insights->loggedIn());
    }

    public function testTheRenderMeasurementBelongsToThatFirstPage(): void
    {
        $insights = new RequestInsights();
        $insights->beginPage('product', false);
        usleep(2000);
        $insights->endRender();

        $first = $insights->renderMilliseconds();

        self::assertNotNull($first);
        self::assertGreaterThan(0.0, $first);

        // A later pass closing again must not extend or replace it.
        usleep(2000);
        $insights->endRender();

        self::assertSame($first, $insights->renderMilliseconds());
    }

    public function testNothingIsReportedWhenNoPageRendered(): void
    {
        // The cache-hit case: no controller ran, so there is nothing to say. A zero
        // render time would be a real-looking number dragging every average down.
        $insights = new RequestInsights();
        $insights->endRender();

        self::assertNull($insights->pageType());
        self::assertNull($insights->loggedIn());
        self::assertNull($insights->renderMilliseconds());
    }

    public function testResetLetsTheNextRequestStartClean(): void
    {
        // In a long-running process the service outlives the request; without this a page
        // that renders nothing would report the previous one's numbers.
        $insights = new RequestInsights();
        $insights->beginPage('product', true);
        $insights->endRender();

        $insights->reset();

        self::assertNull($insights->pageType());
        self::assertNull($insights->loggedIn());
        self::assertNull($insights->renderMilliseconds());
        self::assertTrue($insights->beginPage('home', false), 'a fresh request must be able to claim it');
    }

    public function testOnlyThePagesOwnPassClosesTheRender(): void
    {
        // The pass that closes the render is the one whose response is the page, so its
        // answer decides which response carries the stash into the cache.
        $insights = new RequestInsights();

        self::assertFalse($insights->endRender(), 'nothing to close before a page began');

        $insights->beginPage('product', false);

        self::assertTrue($insights->endRender());
        self::assertFalse($insights->endRender(), 'a pagelet after the page closes nothing');
    }

    public function testThePageSurvivesTheTripThroughTheCache(): void
    {
        // The miss: the page stashes itself into the response Shopware stores.
        $rendered = new RequestInsights();
        $rendered->beginPage('category', true);
        $rendered->endRender();

        $stored = new Response();
        $rendered->stashOn($stored);

        // The hit: a later request with nothing observed reads it back.
        $hit = new RequestInsights();
        $hit->restoreFrom($stored);

        self::assertSame('category', $hit->pageType());
        self::assertTrue($hit->loggedIn());
        self::assertNull($hit->renderMilliseconds(), 'nothing was rendered for the hit');
    }

    public function testTheStashNeverReachesTheVisitor(): void
    {
        $insights = new RequestInsights();
        $insights->beginPage('product', false);

        $response = new Response();
        $insights->stashOn($response);
        $insights->restoreFrom($response);

        self::assertFalse($response->headers->has(RequestInsights::PAGE_TYPE_HEADER));
        self::assertFalse($response->headers->has(RequestInsights::LOGGED_IN_HEADER));
    }

    public function testWhatThisRequestObservedWinsOverTheStoredCopy(): void
    {
        $insights = new RequestInsights();
        $insights->beginPage('product', false);

        $response = new Response();
        $response->headers->set(RequestInsights::PAGE_TYPE_HEADER, 'home');
        $response->headers->set(RequestInsights::LOGGED_IN_HEADER, 'yes');

        $insights->restoreFrom($response);

        self::assertSame('product', $insights->pageType());
        self::assertFalse($insights->loggedIn());
    }

    public function testNothingIsStashedWithoutAPage(): void
    {
        // A pagelet or an endpoint: no page type, so nothing for a hit to inherit.
        $response = new Response();
        (new RequestInsights())->stashOn($response);

        self::assertFalse($response->headers->has(RequestInsights::PAGE_TYPE_HEADER));
        self::assertFalse($response->headers->has(RequestInsights::LOGGED_IN_HEADER));
    }

    public function testAValueThisClassWouldNotWriteIsDropped(): void
    {
        // Read back from a cache, so checked like any other input before it is published.
        $response = new Response();
        $response->headers->set(RequestInsights::PAGE_TYPE_HEADER, 'product, fm-backend;dur=1');
        $response->headers->set(RequestInsights::LOGGED_IN_HEADER, 'maybe');

        $insights = new RequestInsights();
        $insights->restoreFrom($response);

        self::assertNull($insights->pageType());
        self::assertNull($insights->loggedIn());
        self::assertFalse($response->headers->has(RequestInsights::PAGE_TYPE_HEADER));
    }
}
