<?php

namespace Sarajevo2B\Backend\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Get(
    path: '/admin/stats',
    tags: ['Admin'],
    summary: 'Get admin overview statistics',
    description: 'Administrator-only overview counts and the five most recent reviews.',
    security: [['bearerAuth' => []]],
    responses: [
        new OA\Response(
            response: 200,
            description: 'Admin statistics returned.',
            content: new OA\JsonContent(ref: '#/components/schemas/AdminStatsResponse')
        ),
        new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
        new OA\Response(response: 500, ref: '#/components/responses/InternalServerError'),
    ]
)]
final class AdminPaths
{
}
