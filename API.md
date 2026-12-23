# API Documentation

## Authentication
All endpoints require a Bearer token in the Authorization header: `Authorization: Bearer <token>`

## Videos

### List Videos
`GET /api/videos`

Retrieves a paginated list of videos for the authenticated user.

**Query Parameters**
- `page` (integer, optional): Page number for pagination. Defaults to 1.
- `platform` (string, optional): Filter videos by platform. If provided, returns only videos that have at least one scheduled post for the specified platform.
  - Example: `?platform=youtube`
  - Example: `?platform=tiktok`

**Response**
Returns a JSON object containing a `data` array of videos and pagination links.

### Upload Video
`POST /api/videos`

Uploads a new video file.

**Body Parameters**
- `video` (file, required): The video file to upload.

### Get Video
`GET /api/videos/{id}`

Retrieves details of a specific video.

### Delete Video
`DELETE /api/videos/{id}`

Deletes a video. Note: Cannot delete a video if it has associated scheduled posts.

## Schedule

### List Scheduled Posts
`GET /api/schedule`
...

## Social Accounts

A user can connect several accounts on the same platform. The plan's `max_social_accounts` is the total across all platforms.

### List Accounts
`GET /api/social-accounts`

Returns `{ data: SocialAccount[] }`, including soft-unlinked accounts (`deleted_at` set). Tokens are never returned.

`SocialAccount`: `id`, `platform` (`youtube|tiktok|instagram`), `platform_user_id`, `username`, `account_name`, `label` (user-chosen name or null), `display_name` (`label` → `account_name` → `username`), `email`, `avatar_url`, `is_active`, `is_default`, `deleted_at`.

### Update Account
`PATCH /api/social-accounts/{id}`

**Body Parameters** (all optional)
- `label` (string|null, max 60): empty or null clears it.
- `is_default` (boolean): `true` clears the default flag on the user's other accounts of the same platform.

Returns `{ data: SocialAccount }`. 404 for an account the user doesn't own.

### Disconnect Account
`DELETE /api/social-accounts/{id}?type=soft|hard`

`soft` (default) unlinks the account and keeps its history. `hard` deletes it permanently.

### Connect an Account (OAuth)
`GET /api/auth/{platform}/redirect?mode=add|reconnect&login_hint=`

Returns `{ url }`. The client navigates to it.
- `mode=add`: connect another account. YouTube ignores `login_hint` so the Google account chooser is free.
- `mode=reconnect` (or no mode): `login_hint` is passed to Google.

After authorizing, the platform calls `GET /api/auth/{platform}/callback`, which redirects to the frontend:
- success: `/app/accounts?connected={platform}&account={id}` plus `&reconnected=1` when an existing account was restored
- error: `/app/accounts?error={code}`. Codes: `plan_limit_reached` (only for a new account, never for a reconnect), `{platform}_already_linked` (the account belongs to another Postar user), `{platform}_failed`, `{platform}_denied`, `youtube_missing_scopes`, `instagram_missing_scopes`, `instagram_not_professional`.

## Posts

### Schedule / Publish a Post
`POST /api/posts`

**Body Parameters**
- `video_id` (string, required): the post (draft) id.
- `social_account_ids` (int[], required unless `platforms` is sent): the accounts to publish to. Each must be one of the user's connected, active accounts.
- `platforms` (string[], legacy): used only when `social_account_ids` is missing. Each platform maps to the user's single active account on it.
  - no account on a platform → 422 `{ error: "Some platforms are not connected to your account.", missing: [...] }`
  - several accounts on a platform → 422 `{ error: "ambiguous_platform", message, platforms: [...] }`
- `youtube_options`, `tiktok_options`, `instagram_options` (object, optional): defaults for every selected account of that platform.
- `account_options` (object, optional): per-account overrides keyed by account id, e.g. `{ "15": { "privacy_level": "SELF_ONLY" } }`. Each key must also be in `social_account_ids`. Values are validated against that account's platform.
- `publish_at` (ISO date, optional): empty means publish now.
- `caption`, `title`, `media_order` (optional).

Option fields:
- YouTube: `privacy` (`public|unlisted|private`), `category`, `keywords`, `madeForKids`
- TikTok: `privacy_level` (`PUBLIC_TO_EVERYONE|MUTUAL_FOLLOW_FRIENDS|FOLLOWER_OF_CREATOR|SELF_ONLY`), `disable_comment`, `disable_duet`, `disable_stitch`, `video_cover_timestamp_ms`, `photo_cover_index`, `auto_add_music`, `commercial_content_toggle`, `brand_organic_toggle`, `brand_content_toggle`
- Instagram: `share_to_feed`

Each target's stored `platform_options` = the platform defaults merged with that account's overrides. Unknown keys are dropped.

TikTok's rules are checked on those merged options for every TikTok account, on create and update. Errors are 422 validation errors keyed `account_options.{id}.{field}`:
- `privacy_level` is required (there is no default);
- `commercial_content_toggle` on needs `brand_organic_toggle` and/or `brand_content_toggle`;
- `brand_content_toggle` can't be combined with `SELF_ONLY`.

Interactions are off unless `disable_comment` / `disable_duet` / `disable_stitch` is explicitly `false`.

### Update a Post
`PUT /api/posts/{id}`

Same target fields as above (`social_account_ids` + options, or legacy `platform`), all optional. When targets are sent, the post's targets are synced:
- pending targets for accounts no longer listed are deleted;
- listed accounts get a pending target (created, or options refreshed);
- targets that already left `pending` (publishing, published, failed) are never changed.

Without target fields only `title`, `caption` and `publish_at` change.

### List Posts
`GET /api/posts`

Filters: `status`, `date`, `month` (`YYYY-MM`), `day`, `platform`, `social_account_id`, `search`.

### Target Status
Each post's `targets[]` carries its own `status`: `pending` (scheduled) → `uploading` → `processing` → `published` or `failed` (`error_message` says why).

When YouTube's daily limits are used up, the target stays `pending` with:
- `deferred_until` (ISO date): when it will be tried again automatically;
- `deferred_reason`: `youtube_project_quota` (Postar's API quota; tried again after midnight Pacific Time) or `youtube_channel_upload_limit` (the channel's own limit; tried again after 24 hours).

## TikTok

### Creator Info
`GET /api/tiktok/creator-info?account_id={id}`

Nickname, allowed privacy levels and max video duration for one TikTok account. Without `account_id`, the first active TikTok account is used (older clients). 404 if the account isn't the user's active TikTok account.

Errors:
- 409 `{ error, code: "tiktok_cannot_post_now", tiktok_code }`: the creator can't post right now; stop and ask to try again later.
- 500 `{ error, code: "tiktok_creator_info_failed" }`: the request itself failed; it can be retried.
