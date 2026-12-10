<?php

namespace Botble\RealEstate\Http\Requests;

use App\Rules\ConsultPhoneNumber;
use App\Support\PhoneNumberNormalizer;
use Botble\Base\Rules\OnOffRule;
use Botble\Captcha\Facades\Captcha;
use Botble\RealEstate\Enums\ConsultCustomFieldTypeEnum;
use Botble\RealEstate\Facades\RealEstateHelper;
use Botble\RealEstate\Models\ConsultCustomField;
use Botble\Support\Http\Requests\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class SendConsultRequest extends Request
{
    protected Collection $customFields;

    public function rules(): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:220'],
            'email' => ['nullable', 'email'],
            'phone' => ['bail', 'required', 'string', new ConsultPhoneNumber()],
            'content' => ['required', 'string'],
        ];

        if (is_plugin_active('captcha')) {
            $rules += Captcha::rules();
        }

        $availableMandatoryFields = RealEstateHelper::enabledMandatoryFieldsAtConsultForm();
        $hiddenFields = RealEstateHelper::getHiddenFieldsAtConsultForm();

        if ($hiddenFields) {
            Arr::forget($rules, array_values(array_diff($hiddenFields, ['phone'])));
        }

        if ($availableMandatoryFields) {
            foreach ($availableMandatoryFields as $value) {
                if (! isset($rules[$value])) {
                    continue;
                }

                if (is_string($rules[$value])) {
                    $rules[$value] = str_replace('nullable', 'required', $rules[$value]);

                    continue;
                }

                if (is_array($rules[$value])) {
                    $rules[$value] = array_merge(['required'], array_filter($rules[$value], fn ($item) => $item !== 'nullable'));
                }
            }
        }

        $customFields = $this->getCustomFields();

        if ($customFields->isNotEmpty()) {
            $rules['consult_custom_fields'] = ['required', 'array'];
        }

        foreach ($customFields as $customField) {
            $customFieldRules = [$customField->required ? 'required' : 'nullable'];

            $rules["consult_custom_fields.$customField->id"] = match ($customField->type->getValue()) {
                ConsultCustomFieldTypeEnum::TEXT, ConsultCustomFieldTypeEnum::DROPDOWN, ConsultCustomFieldTypeEnum::RADIO, ConsultCustomFieldTypeEnum::DATE => [...$customFieldRules, 'string', 'max:255'],
                ConsultCustomFieldTypeEnum::TEXTAREA => [...$customFieldRules, 'string', 'max:1000'],
                ConsultCustomFieldTypeEnum::NUMBER => [...$customFieldRules, 'numeric'],
                ConsultCustomFieldTypeEnum::CHECKBOX => [new OnOffRule()],
                default => $customFieldRules,
            };
        }

        $rules['phone'] = ['bail', 'required', 'string', new ConsultPhoneNumber()];

        return $rules + \App\Support\LeadAttribution::rules();
    }

    public function messages(): array
    {
        return [
            'phone.required' => PhoneNumberNormalizer::REQUIRED_MESSAGE,
            ...\App\Support\LeadAttribution::messages(),
        ];
    }

    protected function prepareForValidation(): void
    {
        $phone = $this->input('phone');

        if (is_string($phone)) {
            $this->merge(['phone' => trim($phone)]);
        }
    }

    protected function passedValidation(): void
    {
        $normalized = PhoneNumberNormalizer::normalize($this->input('phone'));

        if ($normalized === null) {
            throw ValidationException::withMessages([
                'phone' => [PhoneNumberNormalizer::INVALID_MESSAGE],
            ]);
        }

        $this->merge(['phone' => $normalized]);
    }

    public function attributes(): array
    {
        $attributes = [
            'name' => trans('plugins/real-estate::consult.form_name'),
            'phone' => trans('plugins/real-estate::consult.form_phone'),
            'email' => trans('plugins/real-estate::consult.form_email'),
            'content' => trans('plugins/real-estate::consult.form_content'),
            ...\App\Support\LeadAttribution::attributes(),
        ] + (is_plugin_active('captcha') ? Captcha::attributes() : []);

        $customFields = $this->getCustomFields();

        foreach ($customFields as $customField) {
            $attributes["consult_custom_fields.$customField->id"] = $customField->name;
        }

        return $attributes;
    }

    public function bodyParameters(): array
    {
        return [
            'name' => [
                'description' => 'Name of the person making the consultation request',
                'example' => 'John Doe',
            ],
            'email' => [
                'description' => 'Email address of the person making the consultation request',
                'example' => 'john.doe@example.com',
            ],
            'phone' => [
                'description' => 'Phone number of the person making the consultation request',
                'example' => '+1234567890',
            ],
            'content' => [
                'description' => 'Content of the consultation request',
                'example' => 'I am interested in learning more about this property.',
            ],
            'consult_custom_fields' => [
                'description' => 'Custom fields for the consultation request',
                'example' => [
                    '1' => 'Custom field value 1',
                    '2' => 'Custom field value 2',
                ],
            ],
        ];
    }

    protected function getCustomFields(): Collection
    {
        if (isset($this->customFields)) {
            return $this->customFields;
        }

        return $this->customFields = ConsultCustomField::query()
            ->wherePublished()
            ->with('options')
            ->get();
    }
}
