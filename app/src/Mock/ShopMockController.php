<?php

declare(strict_types=1);

namespace App\Mock;

use App\Core\Config;
use App\Core\Request;
use App\Core\Response;
use App\Integration\Shop\WebhookSignature;

/** МОК інтернет-магазину: приймає зворотні вебхуки про статус і перевіряє підпис. */
final class ShopMockController
{
    public function callback(Request $request): Response
    {
        $secret = (string) Config::get('SHOP_WEBHOOK_SECRET', 'shop-webhook-secret');
        if (!WebhookSignature::verify($request->body, $request->header('x-signature'), $secret)) {
            return Response::json(['error' => ['message' => 'bad signature']], 401);
        }

        return Response::json(['received' => true, 'at' => date(DATE_ATOM)]);
    }
}
