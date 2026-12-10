<?php

namespace App\Listeners;

use App\Services\GoHighLevel\GoHighLevelLeadService;
use App\Support\AgentInquiryFormContext;
use App\Support\MortgageCalculatorFormContext;
use App\Support\ServiceInquiryFormContext;
use Botble\Contact\Events\SentContactEvent;
use Botble\Contact\Models\Contact;

class PushContactLeadToGoHighLevel
{
    public function __construct(protected GoHighLevelLeadService $ghl)
    {
    }

    public function handle(SentContactEvent $event): void
    {
        $contact = $event->data;

        if (! $contact instanceof Contact) {
            return;
        }

        $inquiryType = MortgageCalculatorFormContext::inquiryTypeFromCustomFields(
            is_array($contact->custom_fields) ? $contact->custom_fields : null
        ) ?? MortgageCalculatorFormContext::validatedInquiryType(
            request()->input(MortgageCalculatorFormContext::REQUEST_INQUIRY_KEY)
        );

        $fields = is_array($contact->custom_fields) ? $contact->custom_fields : [];
        $withAttribution = function (array $lead) use ($contact, $fields): array {
            $address = trim((string) ($contact->address ?? ''));
            if ($address !== '') {
                $lead['address'] = $address;
            }

            $city = trim((string) ($fields['Current city'] ?? ''));
            if ($city !== '') {
                $lead['city'] = $city;
            }

            $lines = [];
            foreach ($fields as $label => $value) {
                if (! is_scalar($value)) {
                    continue;
                }
                $label = trim((string) $label);
                $value = trim((string) $value);
                if ($label === '' || $value === '') {
                    continue;
                }
                $lines[] = $label . ': ' . $value;
            }
            if ($lines !== []) {
                $lead['note_lines'] = $lines;
            }

            return $lead;
        };

        if (MortgageCalculatorFormContext::isActive() && $inquiryType !== null) {
            $this->ghl->pushAfterResponse($withAttribution(MortgageCalculatorFormContext::buildGhlLead(
                (string) ($contact->name ?? ''),
                (string) ($contact->email ?? ''),
                (string) ($contact->phone ?? ''),
                (string) ($contact->content ?? ''),
                $inquiryType
            )));

            return;
        }

        $serviceKey = ServiceInquiryFormContext::activeKey();
        if ($serviceKey !== null) {
            $this->ghl->pushAfterResponse($withAttribution(ServiceInquiryFormContext::buildGhlLead(
                (string) ($contact->name ?? ''),
                (string) ($contact->email ?? ''),
                (string) ($contact->phone ?? ''),
                (string) ($contact->content ?? ''),
                $serviceKey
            )));

            return;
        }

        if (AgentInquiryFormContext::isActive()) {
            $agent = AgentInquiryFormContext::resolveAgent();
            if ($agent !== null) {
                $this->ghl->pushAfterResponse($withAttribution(AgentInquiryFormContext::buildGhlLead(
                    (string) ($contact->name ?? ''),
                    (string) ($contact->email ?? ''),
                    (string) ($contact->phone ?? ''),
                    (string) ($contact->content ?? ''),
                    $agent
                )));

                return;
            }
        }

        $this->ghl->pushAfterResponse($withAttribution([
            'name' => (string) ($contact->name ?? ''),
            'email' => (string) ($contact->email ?? ''),
            'phone' => (string) ($contact->phone ?? ''),
            'subject' => (string) ($contact->subject ?? ''),
            'message' => (string) ($contact->content ?? ''),
            'source' => 'Contact Us Form — serik.ca',
            'tags' => ['Website Lead', 'Contact Us Form', 'Serik Realty'],
        ]));
    }
}
