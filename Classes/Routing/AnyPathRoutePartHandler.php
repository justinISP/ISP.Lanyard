<?php
declare(strict_types=1);

namespace ISP\Lanyard\Routing;

use Neos\Flow\Mvc\Routing\DynamicRoutePart;

/**
 * Route-Teil, der den ganzen Rest des Pfades schluckt, auch mit
 * Schrägstrichen – für die Auffang-Route der Scanner-API.
 */
class AnyPathRoutePartHandler extends DynamicRoutePart
{
    protected function findValueToMatch($routePath)
    {
        return $routePath !== '' ? $routePath : '';
    }
}
