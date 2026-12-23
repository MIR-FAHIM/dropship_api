<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\SupportTicket;
use App\Service\RecordAccess;

class SupportTicketController extends Controller
{
    public function addSupportTicket(Request $request)
    {
        try {
            $validated = $request->validate([
                'user_id'      => 'required|exists:users,id',
                'order_id'     => 'nullable|exists:orders,id',
                'support_type' => 'required|string|max:100',
                'title'        => 'required|string|max:255',
                'description'  => 'required|string',
                'image_id'     => 'nullable|exists:uploads,id',
            ]);
            if ($deny = RecordAccess::denyUnlessOwner($request, $validated['user_id'])) {
                return $deny;
            }

            $ticket = SupportTicket::create([
                'user_id'      => $validated['user_id'],
                'order_id'     => $validated['order_id'] ?? null,
                'support_type' => $validated['support_type'],
                'title'        => $validated['title'],
                'description'  => $validated['description'],
                'image_id'     => $validated['image_id'] ?? null,
                'status'       => 'open',
                'is_active'    => true,
            ]);

            $ticket->loadMissing('user:id,name,phone,user_type');
            if (strtolower((string) $ticket->user?->user_type) === 'dropshipper') {
                app(\App\Service\AdminAlertService::class)->send(
                    'New support ticket',
                    "{$ticket->user->name}: " . \Illuminate\Support\Str::limit($ticket->title, 80),
                    ['type' => 'support_ticket', 'ticket_id' => (string) $ticket->id, 'user_id' => (string) $ticket->user_id],
                    $ticket->user_id,
                    'support',
                    'support_ticket'
                );
            }

            return response()->json(['success' => true, 'data' => $ticket], 201);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function getAllSupportTicket()
    {
        try {
            $tickets = SupportTicket::with(['user', 'image'])->orderByDesc('id')->get();
            return response()->json(['success' => true, 'data' => $tickets]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function getUserSupportTicket(Request $request, $userId)
    {
        try {
            if ($deny = RecordAccess::denyUnlessOwner($request, $userId, 'You can only view your own records')) {
                return $deny;
            }
            $tickets = SupportTicket::with(['image'])
                ->where('user_id', $userId)
                ->orderByDesc('id')
                ->get();
            return response()->json(['success' => true, 'data' => $tickets]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /support-tickets/admin/user/{userId}  (admin)
     * One user's tickets for the admin dropshipper details page.
     * Query: status (open | in progress | resolved | closed), page, per_page.
     * Response: data = paginator, summary = counts per status for this user (ignores the status filter).
     */
    public function adminUserTickets(Request $request, $userId)
    {
        try {
            $validated = $request->validate([
                'status' => ['nullable', 'string', 'max:50'],
                'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            ]);

            $base = SupportTicket::where('user_id', (int) $userId);

            $counts = (clone $base)
                ->selectRaw('LOWER(status) as status_key, COUNT(*) as total')
                ->groupBy('status_key')
                ->pluck('total', 'status_key');

            $summary = ['total' => (int) $counts->sum()];
            foreach (['open', 'in progress', 'resolved', 'closed'] as $status) {
                $summary[$status] = (int) ($counts[$status] ?? 0);
            }

            $tickets = (clone $base)
                ->with(['image', 'order:id,order_number'])
                ->when(!empty($validated['status']) && $validated['status'] !== 'all',
                    fn ($q) => $q->whereRaw('LOWER(status) = ?', [strtolower($validated['status'])]))
                ->orderByDesc('id')
                ->paginate((int) ($validated['per_page'] ?? 10));

            return response()->json(['success' => true, 'data' => $tickets, 'summary' => $summary]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['success' => false, 'message' => 'Validation failed', 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function editTicket(Request $request, $id)
    {
        try {
            $ticket = SupportTicket::findOrFail($id);
            if ($deny = RecordAccess::denyUnlessOwner($request, $ticket->user_id)) {
                return $deny;
            }

            $validated = $request->validate([
                'order_id'     => 'nullable|exists:orders,id',
                'support_type' => 'sometimes|string|max:100',
                'title'        => 'sometimes|string|max:255',
                'description'  => 'sometimes|string',
                'image_id'     => 'nullable|exists:uploads,id',
                'admin_note'   => 'nullable|string',
            ]);

            if (!RecordAccess::isAdmin($request)) {
                unset($validated['admin_note']); // the admin's answer
            }

            $ticket->update($validated);

            return response()->json(['success' => true, 'data' => $ticket->fresh(['user', 'image'])]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function changeTicketStatus(Request $request, $id)
    {
        try {
            $validated = $request->validate([
                'status'     => 'required|string',
                'admin_note' => 'nullable|string',
            ]);

            $ticket = SupportTicket::findOrFail($id);
            $ticket->status = $validated['status'];
            if (isset($validated['admin_note'])) {
                $ticket->admin_note = $validated['admin_note'];
            }
            $ticket->save();

            return response()->json(['success' => true, 'data' => $ticket]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }
}

