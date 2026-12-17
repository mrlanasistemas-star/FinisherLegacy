<?php

namespace App\Http\Controllers\LegacyTags;

use App\Enums\LegacyTagActivationPlatform;
use App\Support\LegacyTags\TagLinkTarget;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * One validation contract for the NFC self-activation, shared by the API
 * (Api\V1\LegacyTagActivationController) and the Web NFC page
 * (ActivationNfcController) so both accept exactly the same input.
 */
trait ActivationNfcRules
{
    /**
     * `purpose` + `cheer_link_uuid`: the app's "Activar → Tarjeta de ánimo →
     * elige el enlace" (docs/renovacion/tarjeta-animo.md). Optional for
     * stories, so older clients keep working.
     *
     * @return array{activation_code?: ?string, tag_code?: ?string, nfc_uid?: ?string, platform: string, purpose?: ?string, cheer_link_uuid?: ?string, mode?: ?string, story_public_id?: ?string, invite_token?: ?string, holder_name?: ?string}
     */
    protected function validateStart(Request $request): array
    {
        /** @var array{activation_code?: ?string, tag_code?: ?string, nfc_uid?: ?string, platform: string, purpose?: ?string, cheer_link_uuid?: ?string, mode?: ?string, story_public_id?: ?string, invite_token?: ?string, holder_name?: ?string} */
        return $request->validate([
            'activation_code' => ['nullable', 'string', 'max:32', 'required_without:tag_code'],
            'tag_code' => ['nullable', 'string', 'max:200', 'required_without:activation_code'],
            'nfc_uid' => ['nullable', 'string', 'max:64', 'regex:/^[0-9A-Fa-f:\s-]+$/'],
            'platform' => ['required', Rule::enum(LegacyTagActivationPlatform::class)],
            'purpose' => ['nullable', Rule::in(['story', 'cheer'])],
            'cheer_link_uuid' => ['nullable', 'uuid', 'required_if:purpose,cheer'],
            ...self::linkRules(),
        ], [
            ...self::linkMessages(),
            'cheer_link_uuid.required_if' => __('Elige el enlace de ánimo que abrirá esta tarjeta.'),
            'activation_code.required_without' => __('Escribe el código de activación de la tarjeta que venía en el empaque.'),
            'tag_code.required_without' => __('Escribe el código de activación de la tarjeta que venía en el empaque.'),
            'nfc_uid.regex' => __('No pudimos leer bien la pieza. Vuelve a acercarla.'),
        ]);
    }

    /**
     * @return array{written_url: string, nfc_uid?: ?string, mode?: ?string, story_public_id?: ?string, invite_token?: ?string, holder_name?: ?string}
     */
    protected function validateConfirm(Request $request): array
    {
        /** @var array{written_url: string, nfc_uid?: ?string, mode?: ?string, story_public_id?: ?string, invite_token?: ?string, holder_name?: ?string} */
        return $request->validate([
            'written_url' => ['required', 'string', 'max:255'],
            'nfc_uid' => ['nullable', 'string', 'max:64', 'regex:/^[0-9A-Fa-f:\s-]+$/'],
            ...self::linkRules(),
        ], self::linkMessages());
    }

    /**
     * "Varias tarjetas para la misma medalla" (docs/NFC.md §Tarjetas
     * encadenadas). All optional: older clients keep creating a new memory.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function linkRules(): array
    {
        return [
            'mode' => ['nullable', Rule::in(TagLinkTarget::MODES)],
            'story_public_id' => ['nullable', 'string', 'regex:/^[a-z0-9]{8,16}$/', 'required_if:mode,'.TagLinkTarget::MODE_STORY],
            'invite_token' => ['nullable', 'string', 'max:200', 'required_if:mode,'.TagLinkTarget::MODE_INVITE],
            'holder_name' => ['nullable', 'string', 'max:80'],
        ];
    }

    /** @return array<string, string> */
    public static function linkMessages(): array
    {
        return [
            'story_public_id.required_if' => __('Elige el recuerdo al que quieres encadenar esta tarjeta.'),
            'invite_token.required_if' => __('Pega el enlace o código de invitación que te compartieron.'),
            'holder_name.max' => __('El nombre de quien lleva la tarjeta puede tener hasta 80 caracteres.'),
        ];
    }

    /**
     * @return array{reason: string}
     */
    protected function validateFail(Request $request): array
    {
        /** @var array{reason: string} */
        return $request->validate([
            'reason' => ['required', 'string', 'max:120'],
        ]);
    }
}
