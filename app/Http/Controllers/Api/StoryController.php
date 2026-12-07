<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\StoryRailResource;
use App\Http\Resources\StoryResource;
use App\Models\InfluencerStory;
use App\Models\InfluencerStoryProduct;
use App\Models\User;
use App\Services\FollowService;
use App\Services\InfluencerStoryService;
use App\Services\LikeService;
use Illuminate\Http\Request;


class StoryController extends Controller
{
    public function __construct(
        protected InfluencerStoryService $stories,
        protected FollowService $follows,
        protected LikeService $likes,
    ) {}

    /** GET stories/rail (auth): صف "Creators you follow" */
    public function rail(Request $request)
    {
        return StoryRailResource::collection(
            $this->stories->followedRail($request->user())
        );
    }

    /** GET stories/discover: مؤثرين عندهم قصص حالية (للزائر أو لمن لا يتابع أحدًا) */
    public function discover(Request $request)
    {
        return StoryRailResource::collection(
            $this->stories->discoverRail($request->user('sanctum'))
        );
    }

    /** GET influencers/{key}/stories: قصص مؤثر واحد بالترتيب (الأقدم أولًا) */
public function creator(Request $request, string $key)
{
    $influencer = User::influencers()
        ->active()
        ->byCreatorKey($key)
        ->with('influencerProfile')
        ->firstOrFail();

    $viewer  = $request->user('sanctum');
    $stories = $this->stories->storiesFor($influencer, $viewer);

    return StoryResource::collection($stories)->additional([
        'influencer' => [
            'id'            => $influencer->id,
            'name'          => $influencer->name,
            'slug'          => $influencer->influencerProfile?->handle,
            'avatar'        => $influencer->avatar,
            'cover_image'   => $influencer->influencerProfile?->cover_image,
            'is_following'  => $viewer ? $this->follows->isFollowing($viewer, $influencer->id) : false,
          'followers_count' => (int) ($this->follows->followersCounts([$influencer->id])[$influencer->id] ?? 0),
            'stories_count' => $stories->count(),
            'seen_count'    => $viewer ? $stories->where('is_seen', true)->count() : null,
        ],
    ]);
}


/** GET stories/featured: أفضل مؤثر حسب الطلبات المسلّمة آخر 7 أيام */
public function featured(Request $request)
{
    $viewer = $request->user('sanctum');
    $winner = $this->stories->discoverRail($viewer, 1)->first();

    if (!$winner) {
        return response()->json(['data' => null]);
    }

    $winner->loadMissing('influencerProfile');

    $followersCount = (int) ($this->follows->followersCounts([$winner->id])[$winner->id] ?? 0);

    $isFollowing = $viewer
        ? $this->follows->isFollowing($viewer, $winner->id)
        : false;

    return response()->json([
        'data' => [
            'id'                => (int) $winner->id,
            'slug'              => $winner->influencerProfile?->handle,
            'name'              => (string) $winner->name,
            'avatar'            => $winner->avatar,
            'cover_image'       => $winner->influencerProfile?->cover_image,
            'instagram_url'     => $winner->influencerProfile?->instagram_url,
            'conversions_count' => (int) ($winner->weekly_delivered_orders_count ?? 0),
            'is_following'      => $isFollowing,
            'followers_count'   => $followersCount,
            'stories_count'     => (int) $winner->stories_count,
            'seen_count'        => $winner->seen_count,
            'has_stories'       => (bool) $winner->has_stories,
            'has_unseen'        => (bool) $winner->has_unseen,
        ],
    ]);
}


  /** POST stories/{id}/view (auth): يسجّل المشاهدة (مرة واحدة لكل مستخدم) ويرجّع القصة كاملة */
public function view(Request $request, int $id)
{
    $story = InfluencerStory::visible()->findOrFail($id);

    $this->stories->markViewed($story, $request->user());

    $story->load(['influencer', 'storyProducts.product', 'storyProducts.promotionalLink']);
    $story->setAttribute('is_seen', true);

    return new \App\Http\Resources\StoryResource($story);
}

    /** POST stories/{id}/like (auth) */
    public function like(Request $request, int $id)
    {
        $story = InfluencerStory::visible()->findOrFail($id);

        return response()->json($this->likes->likeStory($request->user(), $story));
    }

    /** DELETE stories/{id}/like (auth) */
    public function unlike(Request $request, int $id)
    {
        $story = InfluencerStory::findOrFail($id);

        return response()->json($this->likes->unlikeStory($request->user(), $story));
    }
}