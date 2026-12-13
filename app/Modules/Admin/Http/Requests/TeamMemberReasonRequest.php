<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

/** Deactivating or reactivating a member of the operator team: the reason, and nothing else. */
final class TeamMemberReasonRequest extends TeamWriteRequest {}
