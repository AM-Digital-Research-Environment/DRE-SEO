<?php
declare(strict_types=1);

namespace DRESeo\Test\Integration;

use DRESeo\Controller\CitationController;
use DRESeo\Service\CitationData;
use DRESeo\Service\CitationExport;
use DRESeo\Service\Controller\CitationControllerFactory;
use DRESeo\Service\DefaultSite;
use DRESeo\Test\Integration\Double\FixedItem;
use DRESeo\Test\Integration\Double\FixedSite;
use Laminas\Http\Request;
use Laminas\Http\Response;
use Laminas\Mvc\Controller\PluginManager;
use Laminas\Mvc\MvcEvent;
use Laminas\Router\Http\TreeRouteStack;
use Laminas\Router\RouteMatch;
use Laminas\Uri\Http as HttpUri;
use Laminas\View\Helper\Url;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Exception\NotFoundException;
use Omeka\Api\Manager;
use Omeka\Api\Response as ApiResponse;
use Omeka\Entity\User;

/**
 * /cite/{id}/{format} dispatched through Laminas' real controller stack: what a
 * reference manager gets for a public item, a private one and a format that
 * does not exist, and how it revalidates.
 */
final class CitationControllerTest extends OmekaTestCase
{
    /** @var array<int,FixedItem> what the API answers, by id */
    private array $items = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->items = [
            7 => new FixedItem(7, 'A public record', true, new \DateTime('2026-03-04 05:06:07 UTC'), [1 => new FixedSite()]),
            8 => new FixedItem(8, 'A private record', false),
            // An ICDL record: held by its own site only, not the default one.
            70 => new FixedItem(70, 'An ICDL record', true, null, [3 => new FixedSite(3, 'icdl', 'ICDL')]),
            71 => new FixedItem(71, 'A shared record', true, null, [3 => new FixedSite(3, 'icdl', 'ICDL'), 1 => new FixedSite()]),
            72 => new FixedItem(72, 'A private-site record', true, null, [4 => new FixedSite(4, 'draft', 'Draft', false)]),
            73 => new FixedItem(73, 'An unassigned record', true, null, []),
        ];
        $api = $this->createStub(Manager::class);
        $api->method('read')->willReturnCallback(function (string $resource, $id): ApiResponse {
            if ($resource === 'sites') {
                return new ApiResponse(new FixedSite());
            }
            // Omeka's API answers an unknown id, or one the visitor may not
            // see, with a NotFoundException.
            return isset($this->items[$id]) ? new ApiResponse($this->items[$id]) : throw new NotFoundException();
        });
        $this->services->setAllowOverride(true);
        $this->services->setService('Omeka\ApiManager', $api);
        $this->services->setService(DefaultSite::class, new DefaultSite($api, $this->settings));
        $this->settings->set('default_site', 1);
    }

    /** @param array<string,string> $headers */
    private function dispatch(int $id, string $format, array $headers = []): Response
    {
        $event = new MvcEvent();
        $event->setRouteMatch(new RouteMatch([
            'controller' => CitationController::class,
            'action' => 'index',
            'id' => (string) $id,
            'format' => $format,
        ]));

        $request = new Request();
        foreach ($headers as $name => $value) {
            $request->getHeaders()->addHeaderLine($name, $value);
        }
        $controller = (new CitationControllerFactory())($this->services, CitationController::class);
        $controller->setPluginManager(new PluginManager($this->services));
        $controller->setEvent($event);
        $response = $controller->dispatch($request, new Response());
        $this->assertInstanceOf(Response::class, $response);
        return $response;
    }

    public function testAPublicItemDownloadsWithCacheValidators(): void
    {
        $response = $this->dispatch(7, 'bibtex');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('A public record', $response->getContent());
        $headers = $response->getHeaders();
        $this->assertSame('application/x-bibtex; charset=utf-8', $headers->get('Content-Type')->getFieldValue());
        $this->assertSame('*', $headers->get('Access-Control-Allow-Origin')->getFieldValue());
        $this->assertSame('max-age=300, public', $headers->get('Cache-Control')->getFieldValue());
        $this->assertSame('noindex', $headers->get('X-Robots-Tag')->getFieldValue());
        $this->assertFalse($headers->has('Last-Modified'), 'the body, not the item, is the validator');
        $this->assertStringStartsWith('attachment; filename="', $headers->get('Content-Disposition')->getFieldValue());
        $this->assertMatchesRegularExpression('/^"[^"]+"$/', $headers->get('ETag')->getFieldValue());
    }

    public function testARecordTheDefaultSiteDoesNotHoldIsCitedAtItsOwnSite(): void
    {
        $icdl = json_decode($this->dispatch(70, 'csljson')->getContent(), true);
        $this->assertSame('https://example.test/s/icdl/item/70', $icdl[0]['URL'] ?? null, 'never an AMIRA address that would not show it');

        $shared = json_decode($this->dispatch(71, 'csljson')->getContent(), true);
        $this->assertSame('https://example.test/s/amira/item/71', $shared[0]['URL'] ?? null, 'the default site wins when it holds the record');

        $this->assertSame(404, $this->dispatch(72, 'csljson')->getStatusCode(), 'an item held only by a private site is not cited under the default site');
        $this->assertSame(404, $this->dispatch(73, 'csljson')->getStatusCode(), 'an item held by no site is not cited');
    }

    public function testAConditionalRequestForTheCurrentCopyIsAnswered304WithoutABody(): void
    {
        $etag = $this->dispatch(7, 'ris')->getHeaders()->get('ETag')->getFieldValue();

        $revalidated = $this->dispatch(7, 'ris', ['If-None-Match' => $etag]);

        $this->assertSame(304, $revalidated->getStatusCode());
        $this->assertSame('', $revalidated->getContent());
        $this->assertSame($etag, $revalidated->getHeaders()->get('ETag')->getFieldValue());
        $this->assertSame('*', $revalidated->getHeaders()->get('Access-Control-Allow-Origin')->getFieldValue());
        $this->assertSame('max-age=300, public', $revalidated->getHeaders()->get('Cache-Control')->getFieldValue());
        $this->assertFalse($revalidated->getHeaders()->has('Content-Disposition'), 'a 304 has no body to name');

        $stale = $this->dispatch(7, 'ris', ['If-None-Match' => '"another"']);
        $this->assertSame(200, $stale->getStatusCode());
    }

    public function testACorrectedLinkedRecordIsServedAlthoughTheItemDidNotChange(): void
    {
        $before = $this->dispatch(7, 'csljson');
        $oldEtag = $before->getHeaders()->get('ETag')->getFieldValue();

        // A linked author's corrected name changes the citation, not the cited
        // item's modification time: the same item, the same date, a new body.
        $this->items[7] = new FixedItem(7, 'A corrected record', true, new \DateTime('2026-03-04 05:06:07 UTC'), [1 => new FixedSite()]);
        // A later request, which builds its citations afresh: CitationData
        // keeps what it built for the rest of its own request.
        $this->services->setService(CitationData::class, $this->services->build(CitationData::class));

        $sinceThen = $this->dispatch(7, 'csljson', ['If-Modified-Since' => 'Wed, 04 Mar 2026 05:06:07 GMT']);
        $this->assertSame(200, $sinceThen->getStatusCode(), 'a date says nothing about linked records');
        $this->assertStringContainsString('A corrected record', $sinceThen->getContent());

        $stale = $this->dispatch(7, 'csljson', ['If-None-Match' => $oldEtag]);
        $this->assertSame(200, $stale->getStatusCode());
        $this->assertStringContainsString('A corrected record', $stale->getContent());
        $newEtag = $stale->getHeaders()->get('ETag')->getFieldValue();
        $this->assertNotSame($oldEtag, $newEtag);

        $current = $this->dispatch(7, 'csljson', ['If-None-Match' => $newEtag]);
        $this->assertSame(304, $current->getStatusCode());
        $this->assertSame('', $current->getContent());
    }

    public function testAuthenticatedDownloadsAndRevalidationsArePrivateAndNotStored(): void
    {
        $this->authentication->getStorage()->write(new User());

        $response = $this->dispatch(7, 'ris');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('A public record', $response->getContent());
        $this->assertSame('no-store, private', $response->getHeaders()->get('Cache-Control')->getFieldValue());
        $etag = $response->getHeaders()->get('ETag')->getFieldValue();

        $revalidated = $this->dispatch(7, 'ris', ['If-None-Match' => $etag]);

        $this->assertSame(304, $revalidated->getStatusCode());
        $this->assertSame('', $revalidated->getContent());
        $this->assertSame('no-store, private', $revalidated->getHeaders()->get('Cache-Control')->getFieldValue());
    }

    public function testAPrivateOrUnknownItemOrAnUnknownFormatIsNotFound(): void
    {
        $this->assertSame(404, $this->dispatch(8, 'bibtex')->getStatusCode(), 'a private item');
        $this->assertSame('', $this->dispatch(8, 'bibtex')->getContent());
        $this->assertSame(404, $this->dispatch(9, 'bibtex')->getStatusCode(), 'an id the API does not answer');
        $this->assertSame(404, $this->dispatch(7, 'docx')->getStatusCode(), 'a format not offered');
    }

    public function testTheDownloadsAreOffWhenTheCitationTagsAre(): void
    {
        $this->settings->set('dre_seo_citation_meta', '0');

        $this->assertSame(404, $this->dispatch(7, 'bibtex')->getStatusCode());
    }

    public function testDownloadLinksAreAssembledFromTheModulesRoute(): void
    {
        $router = TreeRouteStack::factory(['routes' => [
            CitationExport::ROUTE => $this->config['router']['routes'][CitationExport::ROUTE],
        ]]);
        $this->assertInstanceOf(TreeRouteStack::class, $router);
        $router->setRequestUri(new HttpUri('https://example.test/'));
        // An Omeka installed under a path keeps it in the link.
        $router->setBaseUrl('/omeka');
        $view = new PhpRenderer();
        $url = $view->getHelperPluginManager()->get('url');
        $this->assertInstanceOf(Url::class, $url);
        $url->setRouter($router);

        $this->assertSame('https://example.test/omeka/cite/7/bibtex', CitationExport::url($view, 7, 'bibtex'));
    }
}
