# 💼linkedinmcp💼

one small php helper and mcp server for linkedin posting and your own member data. two apps, separate tokens, one tool set.

## php

```sh
composer require vielhuber/linkedinmcp
```

```php
use vielhuber\linkedinmcp\linkedinmcp;

$linkedin = new linkedinmcp();
$linkedin->profile();
$linkedin->snapshot(domain: 'PROFILE', start: 0);
$linkedin->posts(start: 0);
$linkedin->activity(startTime: $processedAt, count: 10);
$linkedin->memberAuthorization();
$linkedin->createPost(text: 'your approved text');
$linkedin->createPost(text: 'your approved text', articleUrl: 'https://example.com', title: 'your title');
$linkedin->createPost(text: 'your approved text', mediaUrn: $mediaUrn);
$linkedin->updatePost(postUrn: $postUrn, text: 'your approved replacement');
$linkedin->deletePost(postUrn: $postUrn);
$linkedin->uploadImage(filePath: '/absolute/path/to/image.png');
$linkedin->uploadVideo(filePath: '/absolute/path/to/video.mp4');
$linkedin->videoStatus(videoUrn: $mediaUrn);
```

set `LINKEDIN_POSTING_ACCESS_TOKEN` and `LINKEDIN_MEMBER_ACCESS_TOKEN` privately (or pass `postingAccessToken:` and `memberAccessToken:` to the constructor). only the token for the functions being used is required.

- posting app: sign in with linkedin using openid connect + share on linkedin; scopes `openid profile w_member_social`.
- separate member app: member data portability api (member), member authorization code (3-legged), scope `r_dma_portability_self_serve`. eligibility is region-dependent; self-service access is for the app administrator's own data. never replace the posting token or reuse member-app ids as posting authors.

php oauth: create one `Authorization(clientId: ..., clientSecret: ..., redirectUri: ...)` per app. use `url(state: $state, scopes: $scopes)`, verify persisted unpredictable state, then `exchangeCode($code)` and store credentials privately. `refreshToken($refreshToken)` requires an actually issued refresh token; otherwise repeat consent after expiry. these helpers are not mcp tools.

independent api versions: posting `202610`, member `202312`; override through `LINKEDIN_POSTING_VERSION` / `LINKEDIN_MEMBER_VERSION` or the constructor. marketing and portability have different active versions.

`posts()` selects `MEMBER_SHARE_INFO`; `snapshot()` accepts other [snapshot domains](https://learn.microsoft.com/en-us/linkedin/dma/member-data-portability/shared/snapshot-domain). `start` is a page index: follow pages beyond inaccurate totals until the documented no-data response (http 404). exports may be delayed; there is no home feed or foreign-profile access. `activity()` retains changes collected after consent for 28 days: continue from the latest `processedAt`, deduplicate `activityId`, use `capturedAt` for event time, poll at most hourly.

uploads return a media `id`, not a published post. videos are uploaded in ordered parts and finalized; wait for `videoStatus()` to report `AVAILABLE`. image processing checks may need permissions beyond `w_member_social`. posts support text, one medium or an article, with `PUBLIC` / `CONNECTIONS` visibility. edits change commentary only; edits/deletion require an exact share or ugcpost urn. approve content and targets first; uncertain writes are never automatically retried.

## mcp

```json
{
    "mcpServers": {
        "linkedin": {
            "command": "php",
            "args": ["/absolute/path/to/vendor/bin/mcp-server.php"],
            "env": {
                "LINKEDIN_POSTING_ACCESS_TOKEN": "your-posting-access-token",
                "LINKEDIN_MEMBER_ACCESS_TOKEN": "your-member-access-token"
            }
        }
    }
}
```

11 tools; php methods become snake_case tool names. stdio is private. http requires https and `MCP_TOKEN`.

[posting api](https://learn.microsoft.com/en-us/linkedin/marketing/community-management/shares/posts-api) · [member portability api](https://learn.microsoft.com/en-us/linkedin/dma/member-data-portability/member-data-portability-member/) · [oauth](https://learn.microsoft.com/en-us/linkedin/shared/authentication/authorization-code-flow)
