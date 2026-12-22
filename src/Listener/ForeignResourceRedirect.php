<?php
declare(strict_types=1);

namespace DRESeo\Listener;

use DRESeo\Service\SiteLanguages;
use Laminas\Http\Request as HttpRequest;
use Laminas\Http\Response as HttpResponse;
use Laminas\Mvc\MvcEvent;
use Omeka\Api\Representation\AbstractResourceEntityRepresentation;
use Omeka\Api\Representation\SiteRepresentation;

/**
 * Redirects a record, media or item-set page viewed under a site that does not
 * hold it to the one public site that does (301 Permanent Redirect).
 *
 * Without this, visiting `/s/amira/item/{icdl_id}` or `/s/icdl/item/{amira_id}`
 * renders HTTP 200 inside the wrong site's chrome. The language versions of one
 * site count as one, and the default version is the target. When no public site
 * or several unrelated ones hold the record, no redirect is issued and
 * {@see HeadMetadata} keeps it `noindex` without canonical, citation tags,
 * JSON-LD or Signposting.
 */
final class ForeignResourceRedirect
{
    public function __invoke(MvcEvent $event): ?HttpResponse
    {
        try {
            $routeMatch = $event->getRouteMatch();
            $request = $event->getRequest();
            if ($routeMatch === null || !$request instanceof HttpRequest) {
                return null;
            }
            if (!in_array($request->getMethod(), [HttpRequest::METHOD_GET, HttpRequest::METHOD_HEAD], true)) {
                return null;
            }
            $site = $event->getViewModel()->getVariable('site');
            if (!$site instanceof SiteRepresentation) {
                return null;
            }

            $routeName = (string) $routeMatch->getMatchedRouteName();
            [$resourceName, $id] = self::targetResource($routeName, $routeMatch);
            if ($resourceName === null || $id <= 0) {
                return null;
            }

            $services = $event->getApplication()->getServiceManager();
            try {
                $resource = $services->get('Omeka\ApiManager')->read($resourceName, $id)->getContent();
            } catch (\Throwable $e) {
                return null;
            }
            if (!$resource instanceof AbstractResourceEntityRepresentation) {
                return null;
            }

            /** @var SiteLanguages $languages */
            $languages = $services->get(SiteLanguages::class);
            $targetSite = $languages->redirectSiteFor($resource, $site);
            if ($targetSite === null) {
                return null;
            }

            $url = (string) $resource->siteUrl((string) $targetSite->slug(), true);
            $response = $event->getResponse();
            if ($url === '' || !$response instanceof HttpResponse) {
                return null;
            }
            $response->setStatusCode(HttpResponse::STATUS_CODE_301);
            $response->getHeaders()->addHeaderLine('Location', $url);
            return $response;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * @return array{0:string|null, 1:int}
     */
    private static function targetResource(string $routeName, \Laminas\Router\RouteMatch $routeMatch): array
    {
        if ($routeName === 'site/item-set') {
            return ['item_sets', (int) $routeMatch->getParam('item-set-id', 0)];
        }
        if ($routeName !== 'site/resource-id') {
            return [null, 0];
        }
        $action = (string) $routeMatch->getParam('action', 'show');
        if ($action !== 'show') {
            return [null, 0];
        }
        $controller = (string) $routeMatch->getParam('controller', '');
        $id = (int) $routeMatch->getParam('id', 0);
        return match ($controller) {
            'item', 'Omeka\Controller\Site\Item' => ['items', $id],
            'media', 'Omeka\Controller\Site\Media' => ['media', $id],
            'item-set', 'Omeka\Controller\Site\ItemSet' => ['item_sets', $id],
            default => [null, 0],
        };
    }
}
