<?php

namespace App\Http\Requests\Cargas;

use App\Services\Cargas\SpSync\SpSyncManifest;
use App\Services\Cargas\SpSync\SpSyncPolicy;
use Illuminate\Validation\Rule;

class ImportarGestionesSpRequest extends PreviewGestionesSpRequest
{
    protected function prepareForValidation(): void
    {
        if (! $this->has('mode')) {
            $this->merge(['mode' => (string) config('sp_sync.mode', SpSyncPolicy::MANIFEST)]);
        }
    }

    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'mode' => ['required', Rule::in([SpSyncPolicy::MANIFEST, SpSyncPolicy::OPERATIONAL])],
            'expected_count' => ['nullable', 'required_if:mode,manifest', 'integer', 'min:0'],
            'manifest_reference' => ['nullable', 'required_if:mode,manifest', 'string', 'max:255', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,254}$/'],
            'expected_checksum' => ['nullable', 'regex:/^[a-fA-F0-9]{64}$/'],
        ]);
    }

    public function manifest(): ?SpSyncManifest
    {
        if ($this->validated('mode') === SpSyncPolicy::OPERATIONAL) {
            return null;
        }

        return new SpSyncManifest(
            expectedCount: (int) $this->validated('expected_count'),
            reference: (string) $this->validated('manifest_reference'),
            expectedChecksum: $this->validated('expected_checksum'),
        );
    }

    public function policy(): SpSyncPolicy
    {
        return $this->validated('mode') === SpSyncPolicy::OPERATIONAL
            ? SpSyncPolicy::operational()
            : SpSyncPolicy::manifest();
    }
}
