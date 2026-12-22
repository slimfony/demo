<?php

declare(strict_types=1);

use Demo\Idp\Controller\JwksController;
use Demo\Idp\Controller\RotateController;
use Demo\Idp\Controller\TokenController;
use Slimfony\Core\Health\LivenessController;
use Slimfony\Core\Http\Attributes;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

return static function (RouteCollection $r): void {
    $r->add('healthz', new Route('/healthz', [Attributes::CONTROLLER => LivenessController::class], methods: ['GET']));
    $r->add('jwks', new Route('/.well-known/jwks.json', [Attributes::CONTROLLER => JwksController::class], methods: ['GET']));
    $r->add('rotate', new Route('/rotate', [Attributes::CONTROLLER => RotateController::class], methods: ['POST']));
    $r->add('token', new Route('/token', [Attributes::CONTROLLER => TokenController::class], methods: ['POST']));
};
