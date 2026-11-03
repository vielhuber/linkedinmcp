<?php
declare(strict_types=1);

namespace vielhuber\linkedinmcp;

use vielhuber\simplemcp\Attributes\McpTool;

final class linkedinmcp
{
    private readonly Client $posting;
    private readonly Client $member;

    /**
     * Keep the two applications and their versioned APIs independent.
     */
    public function __construct(
        #[\SensitiveParameter] ?string $postingAccessToken = null,
        #[\SensitiveParameter] ?string $memberAccessToken = null,
        ?string $postingVersion = null,
        ?string $memberVersion = null
    ) {
        $postingAccessToken ??= getenv('LINKEDIN_POSTING_ACCESS_TOKEN') ?: $_ENV['LINKEDIN_POSTING_ACCESS_TOKEN'] ?? '';
        $memberAccessToken ??= getenv('LINKEDIN_MEMBER_ACCESS_TOKEN') ?: $_ENV['LINKEDIN_MEMBER_ACCESS_TOKEN'] ?? '';
        $postingVersion ??= getenv('LINKEDIN_POSTING_VERSION') ?: $_ENV['LINKEDIN_POSTING_VERSION'] ?? '202610';
        $memberVersion ??= getenv('LINKEDIN_MEMBER_VERSION') ?: $_ENV['LINKEDIN_MEMBER_VERSION'] ?? '202312';
        $this->posting = new Client($postingAccessToken, $postingVersion);
        $this->member = new Client($memberAccessToken, $memberVersion);
    }

    /**
     * Resolve the posting application's identity, never the portability application's ID.
     *
     * @return array<mixed>
     */
    #[McpTool(
        description: 'Read the posting account identity through OpenID Connect. Requires openid and profile on the posting app. Its sub is app-specific.'
    )]
    public function profile(): array
    {
        return $this->posting->request('GET', '/v2/userinfo');
    }

    /**
     * Read one snapshot domain and retain the provider's page links.
     *
     * @return array<mixed>
     */
    #[McpTool(
        description: 'Read own member snapshot data. Domains include PROFILE, MEMBER_SHARE_INFO, ALL_COMMENTS, ALL_LIKES and RICH_MEDIA. start is a page index, not a record offset. Data preparation may be delayed. Follow pages even if paging.total is inaccurate; the documented no-data error ends the archive. No general homefeed or foreign-profile access.'
    )]
    public function snapshot(string $domain = 'PROFILE', int $start = 0): array
    {
        if (preg_match('/^[A-Z][A-Z_]+$/D', $domain) !== 1 || $start < 0) {
            throw LinkedInException::failed('Use an uppercase snapshot domain and a nonnegative page index.');
        }
        return $this->member->request('GET', '/rest/memberSnapshotData', [
            'q' => 'criteria',
            'domain' => $domain,
            'start' => $start
        ]);
    }

    /**
     * Select own shared and reshared posts without requiring closed social-read scopes.
     *
     * @return array<mixed>
     */
    #[McpTool(
        description: 'Read own shared and reshared posts through the MEMBER_SHARE_INFO snapshot. Returns dates, URLs, comments and visibility as provided by LinkedIn. start is a page index; this is an export, not the homefeed or a guaranteed complete live post API.'
    )]
    public function posts(int $start = 0): array
    {
        return $this->snapshot('MEMBER_SHARE_INFO', $start);
    }

    /**
     * Keep inclusive processed-time cursors available for lossless downstream deduplication.
     *
     * @return array<mixed>
     */
    #[McpTool(
        description: 'Read own activity changes captured after consent, retained for 28 days. startTime is inclusive epoch milliseconds; continue from the latest processedAt and deduplicate activityId. Use capturedAt for event time. count is 1–50, normally 10; avoid polling more often than hourly.'
    )]
    public function activity(?int $startTime = null, int $count = 10, int $start = 0): array
    {
        if (($startTime !== null && $startTime < 0) || $count < 1 || $count > 50 || $start < 0) {
            throw LinkedInException::failed('Use nonnegative activity cursors and count between 1 and 50.');
        }
        return $this->member->request('GET', '/rest/memberChangeLogs', [
            'q' => 'memberAndApplication',
            'startTime' => $startTime,
            'count' => $count,
            'start' => $start
        ]);
    }

    /**
     * Check when this member application began collecting activity.
     *
     * @return array<mixed>
     */
    #[McpTool(
        description: 'Read the member portability authorization and regulatedAt collection start. IDs belong to the member app and must not be used as posting-app author IDs.'
    )]
    public function memberAuthorization(): array
    {
        return $this->member->request('GET', '/rest/memberAuthorizations', ['q' => 'memberAndApplication']);
    }

    /**
     * Derive the author from the posting token and publish only the selected content kind.
     *
     * @return array<mixed>
     */
    #[McpTool(
        description: 'Publish an explicitly approved text, article, image or video post as the posting account. mediaUrn comes from this posting app upload and must be ready. Choose either mediaUrn or articleUrl, never both. visibility is PUBLIC or CONNECTIONS. Publishing has external effects; never retry uncertain writes blindly.'
    )]
    public function createPost(
        string $text,
        string $visibility = 'PUBLIC',
        ?string $mediaUrn = null,
        ?string $articleUrl = null,
        ?string $title = null
    ): array {
        if (
            trim($text) === '' ||
            preg_match('/^.{1,3000}$/usD', $text) !== 1 ||
            !in_array($visibility, ['PUBLIC', 'CONNECTIONS'], strict: true)
        ) {
            throw LinkedInException::failed('Use 1–3000 text characters and PUBLIC or CONNECTIONS visibility.');
        }
        if ($mediaUrn !== null && $articleUrl !== null) {
            throw LinkedInException::failed('Choose one media URN or article URL.');
        }
        if ($mediaUrn !== null && preg_match('/^urn:li:(image|video|document):[a-zA-Z0-9_-]+$/D', $mediaUrn) !== 1) {
            throw LinkedInException::failed('Use an uploaded LinkedIn media URN from the posting app.');
        }
        if (
            $articleUrl !== null &&
            (!filter_var($articleUrl, FILTER_VALIDATE_URL) ||
                !in_array(parse_url($articleUrl, PHP_URL_SCHEME), ['http', 'https'], strict: true))
        ) {
            throw LinkedInException::failed('Use an HTTP or HTTPS article URL.');
        }
        $body = [
            'author' => $this->postingAuthor(),
            'commentary' => $text,
            'visibility' => $visibility,
            'distribution' => [
                'feedDistribution' => 'MAIN_FEED',
                'targetEntities' => [],
                'thirdPartyDistributionChannels' => []
            ],
            'lifecycleState' => 'PUBLISHED',
            'isReshareDisabledByAuthor' => false
        ];
        if ($mediaUrn !== null) {
            $body['content'] = [
                'media' => array_filter(['id' => $mediaUrn, 'title' => $title], static fn($value) => $value !== null)
            ];
        }
        if ($articleUrl !== null) {
            $body['content'] = [
                'article' => array_filter(
                    ['source' => $articleUrl, 'title' => $title],
                    static fn($value) => $value !== null
                )
            ];
        }
        return $this->posting->request('POST', '/rest/posts', body: $body);
    }

    /**
     * Leave existing attachments, visibility and distribution unchanged.
     *
     * @return array<mixed>
     */
    #[McpTool(
        description: 'Edit only the commentary of an explicitly selected own post. Read existing content before editing. Use the exact share/ugcPost URN; access remains subject to LinkedIn author permissions. Never retry uncertain writes blindly.'
    )]
    public function updatePost(string $postUrn, string $text): array
    {
        if (
            preg_match('/^urn:li:(share|ugcPost):[0-9]+$/D', $postUrn) !== 1 ||
            trim($text) === '' ||
            preg_match('/^.{1,3000}$/usD', $text) !== 1
        ) {
            throw LinkedInException::failed('Use a share or ugcPost URN and 1–3000 text characters.');
        }
        return $this->posting->request(
            'POST',
            '/rest/posts/' . rawurlencode($postUrn),
            body: ['patch' => ['$set' => ['commentary' => $text]]],
            headers: ['X-RestLi-Method: PARTIAL_UPDATE']
        );
    }

    /**
     * Keep deletion explicit and restricted by the posting account's API permissions.
     *
     * @return array<mixed>
     */
    #[McpTool(
        description: 'Delete an explicitly requested own post by exact share/ugcPost URN. Read and confirm the target first. This does not delete portability export records. Never blindly repeat an uncertain deletion.'
    )]
    public function deletePost(string $postUrn): array
    {
        if (preg_match('/^urn:li:(share|ugcPost):[0-9]+$/D', $postUrn) !== 1) {
            throw LinkedInException::failed('Use a share or ugcPost URN.');
        }
        return $this->posting->request(
            'DELETE',
            '/rest/posts/' . rawurlencode($postUrn),
            headers: ['X-RestLi-Method: DELETE']
        );
    }

    /**
     * Upload a local image without publishing a post or assuming processing is complete.
     *
     * @return array<mixed>
     */
    #[McpTool(
        description: 'Upload an explicitly selected local JPG, PNG or GIF file using the posting app. Returns a media id, not a published post. Upload acceptance does not guarantee finished processing; image status reads may require permissions beyond w_member_social.'
    )]
    public function uploadImage(string $filePath): array
    {
        $this->posting->fileSize($filePath);
        $session =
            $this->posting->request(
                'POST',
                '/rest/images',
                ['action' => 'initializeUpload'],
                ['initializeUploadRequest' => ['owner' => $this->postingAuthor()]]
            )['value'] ?? [];
        if (!is_string($session['uploadUrl'] ?? null) || !is_string($session['image'] ?? null)) {
            throw LinkedInException::failed('LinkedIn returned no image upload session.');
        }
        $this->posting->upload($session['uploadUrl'], $filePath);
        return ['id' => $session['image'], 'uploaded' => true];
    }

    /**
     * Stream the provider's ordered video parts and finalize without automatic retries.
     *
     * @return array<mixed>
     */
    #[McpTool(
        description: 'Upload an explicitly selected local MP4 using the posting app. Streams the ordered upload ranges, collects ETags and finalizes the upload. No post is published. Use video_status and require AVAILABLE before publishing; never retry uncertain upload sessions blindly.'
    )]
    public function uploadVideo(string $filePath): array
    {
        $size = $this->posting->fileSize($filePath);
        $session =
            $this->posting->request(
                'POST',
                '/rest/videos',
                ['action' => 'initializeUpload'],
                [
                    'initializeUploadRequest' => [
                        'owner' => $this->postingAuthor(),
                        'fileSizeBytes' => $size,
                        'uploadCaptions' => false,
                        'uploadThumbnail' => false
                    ]
                ]
            )['value'] ?? [];
        if (
            !is_string($session['video'] ?? null) ||
            !is_string($session['uploadToken'] ?? null) ||
            !is_array($session['uploadInstructions'] ?? null) ||
            $session['uploadInstructions'] === []
        ) {
            throw LinkedInException::failed('LinkedIn returned no video upload session.');
        }
        $partIds = [];
        $nextByte = 0;
        foreach ($session['uploadInstructions'] as $instruction) {
            if (
                !is_string($instruction['uploadUrl'] ?? null) ||
                !is_int($instruction['firstByte'] ?? null) ||
                !is_int($instruction['lastByte'] ?? null) ||
                $instruction['firstByte'] !== $nextByte
            ) {
                throw LinkedInException::failed('LinkedIn returned invalid ordered video ranges.');
            }
            $result = $this->posting->upload(
                $instruction['uploadUrl'],
                $filePath,
                $instruction['firstByte'],
                $instruction['lastByte']
            );
            if (!is_string($result['etag'] ?? null) || $result['etag'] === '') {
                throw LinkedInException::failed(
                    'LinkedIn returned no upload part ETag; do not repeat the upload blindly.'
                );
            }
            $partIds[] = $result['etag'];
            $nextByte = $instruction['lastByte'] + 1;
        }
        if ($nextByte !== $size) {
            throw LinkedInException::failed('LinkedIn upload ranges did not cover the complete video.');
        }
        $this->posting->request(
            'POST',
            '/rest/videos',
            ['action' => 'finalizeUpload'],
            [
                'finalizeUploadRequest' => [
                    'video' => $session['video'],
                    'uploadToken' => $session['uploadToken'],
                    'uploadedPartIds' => $partIds
                ]
            ]
        );
        return ['id' => $session['video'], 'uploaded' => true];
    }

    /**
     * Distinguish accepted upload bytes from an actually publishable video.
     *
     * @return array<mixed>
     */
    #[McpTool(
        description: 'Read processing status of a video uploaded with the posting app. Require status AVAILABLE before creating a video post; PROCESSING_FAILED is not success.'
    )]
    public function videoStatus(string $videoUrn): array
    {
        if (preg_match('/^urn:li:video:[a-zA-Z0-9_-]+$/D', $videoUrn) !== 1) {
            throw LinkedInException::failed('Use an uploaded LinkedIn video URN.');
        }
        return $this->posting->request('GET', '/rest/videos/' . rawurlencode($videoUrn));
    }

    /**
     * Resolve the author from the posting app rather than the separate member export.
     */
    private function postingAuthor(): string
    {
        $profile = $this->profile();
        if (!is_string($profile['sub'] ?? null) || preg_match('/^[a-zA-Z0-9_-]+$/D', $profile['sub']) !== 1) {
            throw LinkedInException::failed('The posting account returned no valid member identity.');
        }
        return 'urn:li:person:' . $profile['sub'];
    }
}
