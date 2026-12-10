<?php

namespace App\Http\Controllers;

use App\Support\AgentInquiryFormContext;
use Botble\RealEstate\Models\Account;
use Botble\SeoHelper\Facades\SeoHelper;
use Botble\Theme\Facades\Theme;
use Illuminate\Http\Request;

class AgentContactController
{
    public function show(Request $request, int $account)
    {
        $agent = Account::query()->find($account);

        abort_unless(
            $agent instanceof Account && AgentInquiryFormContext::isContactable($agent),
            404
        );

        $request->merge([
            AgentInquiryFormContext::REQUEST_CONTEXT_KEY => AgentInquiryFormContext::CONTEXT_KEY,
            AgentInquiryFormContext::REQUEST_AGENT_KEY => $agent->getKey(),
        ]);

        $title = 'Contact ' . trim((string) $agent->name);

        SeoHelper::setTitle($title);
        Theme::set('pageTitle', $title);
        Theme::set('pageH1ProvidedByContent', true);
        Theme::breadcrumb()
            ->add(__('Home'), url('/'))
            ->add($agent->name, $agent->url)
            ->add(__('Contact'));

        return Theme::scope('real-estate.agent-contact', ['account' => $agent])->render();
    }
}
