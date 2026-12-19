<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveOnlineStore;
use App\Http\Resources\Store\ShopResource;
use App\Models\OnlineStore;
use Illuminate\Http\Request;

class ShopController extends Controller
{
    public function show(Request $request): ShopResource
    {
        /** @var OnlineStore $store */
        $store = $request->attributes->get(ResolveOnlineStore::ATTRIBUTE);

        return new ShopResource($store->load('company:id,currency'));
    }
}
