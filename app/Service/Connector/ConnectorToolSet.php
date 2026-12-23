<?php

namespace App\Service\Connector;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/** Shared by the dropshipper and admin tools. The class lists its tools in tools(). Everything is read-only. */
trait ConnectorToolSet
{
    public function has(string $name): bool
    {
        return isset($this->tools()[$name]);
    }

    public function definitions(): array
    {
        return collect($this->tools())->map(fn (array $tool, string $name) => [
            'name' => $name,
            'title' => $tool['title'],
            'description' => $tool['description'],
            'inputSchema' => ['type' => 'object', 'properties' => (object) $tool['properties'], 'required' => $tool['required'] ?? [], 'additionalProperties' => false],
            'annotations' => ['title' => $tool['title'], 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
        ])->values()->all();
    }

    /** @return array<string, mixed>|string the data, or a sentence saying why there is none */
    public function run(string $name, array $input, User $user): array|string
    {
        $tool = $this->tools()[$name];
        $data = Validator::make($input, $tool['rules'])->validate();

        return $this->{$tool['method']}(array_filter($data, fn ($v) => $v !== null && $v !== ''), $user);
    }

    private function time($value): ?string
    {
        return $value ? Carbon::parse($value)->timezone(self::TIMEZONE)->format('Y-m-d H:i') : null;
    }

    private function website(string $path): string
    {
        return rtrim((string) config('app.frontend_url', 'https://resellerbrain.com'), '/') . '/' . $path;
    }
}
