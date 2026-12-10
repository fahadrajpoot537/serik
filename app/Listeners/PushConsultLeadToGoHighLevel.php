<?php

namespace App\Listeners;

use App\Events\ConsultSubmitted;
use App\Services\GoHighLevel\GoHighLevelLeadService;
use App\Support\PhoneNumberNormalizer;

class PushConsultLeadToGoHighLevel
{
    public function __construct(protected GoHighLevelLeadService $ghl)
    {
    }

    public function handle(ConsultSubmitted $event): void
    {
        $consult = $event->consult;
        $phone = PhoneNumberNormalizer::normalize((string) ($consult->phone ?? '')) ?? '';

        $fields = is_array($consult->custom_fields) ? $consult->custom_fields : [];

        $this->ghl->pushAfterResponse([
            'name' => (string) ($consult->name ?? ''),
            'email' => (string) ($consult->email ?? ''),
            'phone' => $phone,
            'message' => \App\Support\LeadAttribution::appendToMessage(
                (string) ($consult->content ?? ''),
                $fields,
                (string) ($consult->ip_address ?? '')
            ),
            'property_name' => $event->propertyName,
            'property_url' => $event->propertyUrl,
            'source' => $event->sourceLabel,
            'tags' => ['Website Lead', 'Property Inquiry', 'Schedule Viewing', $event->sourceTag, 'Serik Realty'],
        ]);
    }
}
