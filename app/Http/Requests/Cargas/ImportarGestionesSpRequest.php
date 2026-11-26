<?php

namespace App\Http\Requests\Cargas;

use App\Services\Cargas\SpSync\SpSyncManifest;

class ImportarGestionesSpRequest extends PreviewGestionesSpRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'expected_count' => ['required', 'integer', 'min:0'],
            'manifest_reference' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,254}$/'],
            'expected_checksum' => ['nullable', 'regex:/^[a-fA-F0-9]{64}$/'],
        ]);
    }

    public function manifest(): SpSyncManifest
    {
        return new SpSyncManifest(
            expectedCount: (int) $this->validated('expected_count'),
            reference: (string) $this->validated('manifest_reference'),
            expectedChecksum: $this->validated('expected_checksum'),
        );
    }
}
