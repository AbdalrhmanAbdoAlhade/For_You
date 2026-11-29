<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\FollowService;
use App\Services\InfluencerStoryService;
use Illuminate\Http\Request;

class FollowController extends Controller
{
    public function __construct(
        protected FollowService $follows
    ) {}

    /** POST influencers/{key}/follow */
    public function follow(Request $request, string $key)
    {
        $influencer = User::influencers()->active()->byCreatorKey($key)->firstOrFail();

        return response()->json($this->follows->follow($request->user(), $influencer));
    }

    /** DELETE influencers/{key}/follow */
    public function unfollow(Request $request, string $key)
    {
        $influencer = User::influencers()->byCreatorKey($key)->firstOrFail();

        return response()->json($this->follows->unfollow($request->user(), $influencer));
    }

    /** GET following: كل المؤثرين اللي بتابعهم ("See all") */
    public function following(Request $request)
    {
        $list = $request->user()->following()
            ->where('users.is_active', true)
            ->where('users.type', 'influencer')
            ->with('influencerProfile')
            ->orderBy('users.name')
            ->paginate(20);

        app(InfluencerStoryService::class)->attachStoryCounts($list->getCollection(), $request->user());

        $list->through(fn ($u) => [
            'id'            => $u->id,
            'name'          => $u->name,
            'slug'          => $u->influencerProfile?->handle,
            'avatar'        => $u->avatar,
            'cover_image'   => $u->influencerProfile?->cover_image,
            'stories_count' => (int) $u->stories_count,
            'seen_count'    => $u->seen_count,
            'has_stories'   => (bool) $u->has_stories,
            'has_unseen'    => (bool) $u->has_unseen,
        ]);

        return response()->json($list);
    }
}