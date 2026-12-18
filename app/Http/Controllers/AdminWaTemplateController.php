<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\WaMessageTemplate;
use App\Models\WaTemplateSend;
use App\Service\WaTemplateService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * WhatsApp message templates (admin panel).
 *
 *   GET    /admin/whatsapp/templates            ?audience=lead,dropshipper  &active=1  &search=
 *   POST   /admin/whatsapp/templates
 *   PUT    /admin/whatsapp/templates/{id}
 *   DELETE /admin/whatsapp/templates/{id}
 *   GET    /admin/whatsapp/templates/variables   placeholders + audiences for the editor
 *   POST   /admin/whatsapp/templates/render      fill a template for one person (lead, ecom lead, user, chat)
 *   POST   /admin/whatsapp/templates/use         record a message that was opened / sent / copied
 *   GET    /admin/whatsapp/templates/sends       ?target_type=&target_id=  recent messages to one person
 */
class AdminWaTemplateController extends Controller
{
    public function __construct(private readonly WaTemplateService $service)
    {
    }

    private function ok($data, string $message = 'OK', int $code = 200)
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data], $code);
    }

    private function fail(string $message, int $code = 422, $errors = null)
    {
        return response()->json(['status' => 'failed', 'message' => $message, 'errors' => $errors], $code);
    }

    private function admin(Request $request)
    {
        return $request->attributes->get('api_user') ?? $request->user();
    }

    public function index(Request $request)
    {
        $query = WaMessageTemplate::query()->with('creator:id,name')->ordered();

        if ($request->filled('audience')) {
            $audiences = array_filter(array_map('trim', explode(',', (string) $request->query('audience'))));
            $query->forAudiences($audiences);
        }
        if ($request->boolean('active')) {
            $query->active();
        }
        if ($request->filled('search')) {
            $s = '%' . trim((string) $request->query('search')) . '%';
            $query->where(fn ($q) => $q->where('name', 'like', $s)->orWhere('body', 'like', $s));
        }

        return $this->ok($query->get());
    }

    public function store(Request $request)
    {
        try {
            $data = $this->validated($request, false);
        } catch (ValidationException $e) {
            return $this->fail('Validation failed', 422, $e->errors());
        }
        $adminId = $this->admin($request)?->id;

        $template = WaMessageTemplate::create(array_merge($data, [
            'created_by' => $adminId,
            'updated_by' => $adminId,
            'sort_order' => $data['sort_order'] ?? ((int) WaMessageTemplate::max('sort_order') + 1),
        ]));

        return $this->ok($this->withWarnings($template), 'Template saved', 201);
    }

    public function update(Request $request, $id)
    {
        $template = WaMessageTemplate::find($id);
        if (!$template) {
            return $this->fail('Template not found', 404);
        }
        try {
            $data = $this->validated($request, true);
        } catch (ValidationException $e) {
            return $this->fail('Validation failed', 422, $e->errors());
        }

        $template->update(array_merge($data, ['updated_by' => $this->admin($request)?->id]));

        return $this->ok($this->withWarnings($template->fresh('creator:id,name')), 'Template updated');
    }

    public function destroy($id)
    {
        $template = WaMessageTemplate::find($id);
        if (!$template) {
            return $this->fail('Template not found', 404);
        }
        $template->delete(); // soft delete: the send history keeps its template name

        return $this->ok(null, 'Template deleted');
    }

    public function variables()
    {
        $vars = [];
        foreach (WaTemplateService::VARIABLES as $key => [$label, $example]) {
            $vars[] = ['key' => $key, 'label' => $label, 'example' => $example];
        }

        return $this->ok([
            'variables' => $vars,
            'audiences' => WaMessageTemplate::AUDIENCES,
            'lead_roles' => Lead::allRoles(),
            'sample' => WaTemplateService::sampleValues(),
        ]);
    }

    /**
     * Fill a template (template_id) or any text (body) for one person.
     * Returns the text, the phone, a ready wa.me link, which placeholders had no value,
     * and the audiences that suit this person (to filter the template list).
     */
    public function render(Request $request)
    {
        try {
            $data = $request->validate([
                'template_id' => ['nullable', 'integer'],
                'body' => ['nullable', 'string', 'max:4096'],
                'target_type' => ['required', Rule::in(WaTemplateSend::TARGET_TYPES)],
                'target_id' => ['nullable', 'integer'],
                'phone' => ['nullable', 'string', 'max:32'],
                'sample' => ['nullable', 'boolean'],
            ]);
        } catch (ValidationException $e) {
            return $this->fail('Validation failed', 422, $e->errors());
        }

        $body = $data['body'] ?? null;
        $template = null;
        if (!empty($data['template_id'])) {
            $template = WaMessageTemplate::find($data['template_id']);
            if (!$template) {
                return $this->fail('Template not found', 404);
            }
            $body ??= $template->body;
        }

        if (!empty($data['sample'])) {
            $context = ['values' => WaTemplateService::sampleValues(), 'phone' => null, 'name' => null, 'audiences' => []];
        } else {
            $context = $this->service->context($data['target_type'], $data['target_id'] ?? null, $this->admin($request), $data['phone'] ?? null);
            if (!$context) {
                return $this->fail('Contact not found', 404);
            }
        }

        $rendered = $body !== null ? WaTemplateService::render($body, $context['values']) : ['text' => '', 'missing' => []];

        return $this->ok([
            'template_id' => $template?->id,
            'text' => $rendered['text'],
            'missing' => $rendered['missing'],
            'phone' => $context['phone'],
            'name' => $context['name'],
            'audiences' => $context['audiences'],
            'wa_link' => WaTemplateService::waLink($context['phone'], $rendered['text']),
        ]);
    }

    /** The admin opened WhatsApp with the message, sent it from the CRM, or copied it. */
    public function recordUse(Request $request)
    {
        try {
            $data = $request->validate([
                'template_id' => ['nullable', 'integer', 'exists:wa_message_templates,id'],
                'target_type' => ['required', Rule::in(WaTemplateSend::TARGET_TYPES)],
                'target_id' => ['nullable', 'integer'],
                'phone' => ['nullable', 'string', 'max:32'],
                'channel' => ['required', Rule::in(WaTemplateSend::CHANNELS)],
                'body' => ['nullable', 'string', 'max:4096'], // empty: the chat was opened without a message
            ]);
        } catch (ValidationException $e) {
            return $this->fail('Validation failed', 422, $e->errors());
        }

        $send = $this->service->recordUse($data, $this->admin($request));

        return $this->ok([
            'send' => $send,
            'wa_link' => WaTemplateService::waLink($data['phone'] ?? null, $data['body'] ?? null),
        ], 'Saved', 201);
    }

    public function sends(Request $request)
    {
        $query = WaTemplateSend::with(['template:id,name', 'sender:id,name'])->orderByDesc('id');

        if ($request->filled('target_type')) {
            $query->where('target_type', $request->query('target_type'));
        }
        if ($request->filled('target_id')) {
            $query->where('target_id', (int) $request->query('target_id'));
        }
        if ($request->filled('template_id')) {
            $query->where('template_id', (int) $request->query('template_id'));
        }

        return $this->ok($query->limit(min(100, max(1, (int) $request->query('limit', 20))))->get());
    }

    /* ------------------------------------------------------------------ */

    private function validated(Request $request, bool $partial): array
    {
        $req = $partial ? 'sometimes' : 'required';

        $data = $request->validate([
            'name' => [$req, 'string', 'max:120'],
            'audience' => [$req, 'string', 'max:30', Rule::in(array_values(array_unique(array_merge(WaMessageTemplate::AUDIENCES, Lead::allRoles()))))],
            'language' => ['sometimes', Rule::in(WaMessageTemplate::LANGUAGES)],
            'body' => [$req, 'string', 'max:4096'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ]);

        if (isset($data['body']) && ($unknown = WaTemplateService::unknownKeys($data['body']))) {
            throw ValidationException::withMessages([
                'body' => ['Unknown placeholder: {' . implode('}, {', $unknown) . '}'],
            ]);
        }

        return $data;
    }

    private function withWarnings(WaMessageTemplate $template): WaMessageTemplate
    {
        return $template->setAttribute('preview', WaTemplateService::render($template->body, WaTemplateService::sampleValues())['text']);
    }
}
