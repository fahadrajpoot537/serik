<?php

namespace App\Support;

use Botble\Base\Forms\FieldOptions\SelectFieldOption;
use Botble\Base\Forms\FieldOptions\TextFieldOption;
use Botble\Base\Forms\Fields\SelectField;
use Botble\Base\Forms\Fields\TextField;
use Botble\Base\Forms\FormAbstract;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Required source and city fields, plus the submitter IP, for every public lead form.
 */
final class LeadAttribution
{
    public const HEAR_ABOUT = 'hear_about';

    public const CURRENT_CITY = 'current_city';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            'google' => 'Google',
            'tiktok' => 'TikTok',
            'instagram' => 'Instagram',
            'facebook' => 'Facebook',
            'pinterest' => 'Pinterest',
            'linkedin' => 'LinkedIn',
            'youtube' => 'YouTube',
            'referral' => 'Referral',
            'other' => 'Other',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            self::HEAR_ABOUT => ['required', 'string', Rule::in(array_keys(self::options()))],
            self::CURRENT_CITY => ['required', 'string', 'min:2', 'max:80', 'regex:/^[\p{L}\p{M}0-9][\p{L}\p{M}0-9\s.\'\-]*$/u'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            self::HEAR_ABOUT . '.required' => 'Please tell us how you heard about us.',
            self::HEAR_ABOUT . '.in' => 'Please choose how you heard about us.',
            self::CURRENT_CITY . '.required' => 'Please enter your current city.',
            self::CURRENT_CITY . '.min' => 'Please enter your current city.',
            self::CURRENT_CITY . '.regex' => 'Please enter a valid city name.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        return [
            self::HEAR_ABOUT => 'how you heard about us',
            self::CURRENT_CITY => 'current city',
        ];
    }

    public static function addFields(FormAbstract $form, string $before = 'content'): void
    {
        if ($form->has(self::HEAR_ABOUT) || ! $form->has($before)) {
            return;
        }

        $isConsult = $form instanceof \Botble\RealEstate\Forms\Fronts\ConsultForm;
        $wrapper = $isConsult ? 'ip-group' : 'contact-form-group';
        $css = $isConsult ? 'form-control' : 'form-control style-1';

        $form->addBefore(
            $before,
            self::HEAR_ABOUT,
            SelectField::class,
            SelectFieldOption::make()
                ->label('How did you hear about us?')
                ->required()
                ->choices(['' => 'Select an option'] + self::options())
                ->wrapperAttributes(['class' => $wrapper])
                ->cssClass($css)
        );

        $form->addBefore(
            $before,
            self::CURRENT_CITY,
            TextField::class,
            TextFieldOption::make()
                ->label('Current city')
                ->placeholder('Your current city')
                ->required()
                ->maxLength(80)
                ->wrapperAttributes(['class' => $wrapper])
                ->cssClass($css)
        );
    }

    public static function clientIp(?Request $request = null): ?string
    {
        $request ??= request();

        return VisitorCountry::clientIp($request);
    }

    /**
     * @return array<string, string>
     */
    public static function storedFields(?Request $request = null): array
    {
        $request ??= request();
        $key = (string) $request->input(self::HEAR_ABOUT, '');
        $label = self::options()[$key] ?? '';
        $city = trim(strip_tags((string) $request->input(self::CURRENT_CITY, '')));
        $ip = self::clientIp($request);

        $fields = [];

        if ($label !== '') {
            $fields['How did you hear about us'] = $label;
        }

        if ($city !== '') {
            $fields['Current city'] = $city;
        }

        if (is_string($ip) && $ip !== '') {
            $fields['IP address'] = $ip;
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function applyToConsultPayload(array $data, ?Request $request = null): array
    {
        $request ??= request();
        $existing = is_array($data['custom_fields'] ?? null) ? $data['custom_fields'] : [];
        $data['custom_fields'] = array_merge($existing, self::storedFields($request));

        $ip = self::clientIp($request);
        if (is_string($ip) && $ip !== '') {
            $data['ip_address'] = $ip;
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>|null  $fields
     */
    public static function appendToMessage(string $message, ?array $fields, ?string $ip = null): string
    {
        $lines = [];
        $heard = trim((string) ($fields['How did you hear about us'] ?? ''));
        $city = trim((string) ($fields['Current city'] ?? ''));
        $storedIp = trim((string) ($fields['IP address'] ?? ''));

        if ($heard !== '') {
            $lines[] = 'How did you hear about us: ' . $heard;
        }

        if ($city !== '') {
            $lines[] = 'Current city: ' . $city;
        }

        $ip = trim((string) ($ip ?: $storedIp));
        if ($ip !== '') {
            $lines[] = 'IP address: ' . $ip;
        }

        if ($lines === []) {
            return $message;
        }

        return rtrim($message) . "\n\n" . implode("\n", $lines);
    }
}
