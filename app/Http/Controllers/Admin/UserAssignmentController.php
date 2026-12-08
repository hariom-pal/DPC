<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Authentication\Models\User;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;

/**
 * Role Assignments — the CGPSC Administrator's transfer screen (change items 1
 * and 2).
 *
 * **A separate screen from Edit Account on purpose.** Editing an account changes
 * who the officer *is* — their name, their email, their mobile. Transferring them
 * changes where they work, which is a dated event with a history, and the two
 * being one form is how a typo in an email address ends up recorded as a
 * transfer. This screen shows the history and appends to it; it never edits a
 * past row, because a past posting is a fact about a period that has closed.
 *
 * There is no destroy for an individual assignment.
 *
 * **Read-only since 2026-12-08.** An officer belongs to no department: the AO or
 * AH role comes with an allotment, and a Department Admin is invited on the
 * department's official e-mail. Nobody is posted or transferred here any more;
 * the postings recorded before are shown as they are.
 */
class UserAssignmentController extends Controller
{
    public function index(User $user): View
    {
        return view('admin.users.assignments', [
            'user' => $user,
            'assignments' => $user->assignments()->with('department')->get(),
        ]);
    }
}
