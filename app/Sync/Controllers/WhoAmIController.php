<?php

namespace App\Sync\Controllers;

use App\Sync\SignedInUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WhoAmIController
{
    /**
     * Tell the token's owner who they are and whether they are an admin, and what they may do.
     */
    public function show(Request $request): JsonResponse
    {
        return response()->json((new SignedInUser($request->user()))->whoAmIBody());
    }
}
