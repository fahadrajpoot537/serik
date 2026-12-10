@php
    $intro = \App\Support\AgentProfile::shortBio($account);
    $title = \App\Support\AgentProfile::title($account);
@endphp

<section class="serik-agent-contact flat-section">
    <div class="serik-agent-contact__layout">
        <div class="serik-agent-contact__profile">
            <div class="serik-agent-contact__photo">
                {{ RvMedia::image($account->avatar_url, $account->name, 'medium-square', true, ['width' => 320, 'height' => 320]) }}
            </div>
            <h1 class="serik-agent-contact__name">{{ $account->name }}</h1>
            @if($title !== '')
                <p class="serik-agent-contact__role">{{ $title }}</p>
            @endif
            @if($intro !== '')
                <p class="serik-agent-contact__intro">{{ $intro }}</p>
            @endif
        </div>

        <div class="serik-agent-contact__form">
            <h2 class="serik-agent-contact__form-title">{{ __('Contact') }} {{ $account->name }}</h2>
            {!! \Botble\Contact\Forms\Fronts\ContactForm::createFromArray([
                'display_fields' => 'phone,email,address,subject',
                'mandatory_fields' => 'email,phone',
            ])->renderForm() !!}
        </div>
    </div>
</section>

<style>
.serik-agent-contact__layout {
    display: grid;
    grid-template-columns: minmax(220px, 320px) minmax(0, 1fr);
    gap: 2rem;
    align-items: start;
    padding-bottom: 2rem;
}
.serik-agent-contact__photo img {
    width: 100%;
    height: auto;
    border-radius: 12px;
    object-fit: cover;
}
.serik-agent-contact__name {
    margin: 1rem 0 0.25rem;
    font-size: 1.75rem;
}
.serik-agent-contact__role {
    margin: 0 0 0.75rem;
    color: #5c6770;
}
.serik-agent-contact__intro {
    margin: 0;
    line-height: 1.6;
}
.serik-agent-contact__form-title {
    margin: 0 0 1rem;
    font-size: 1.35rem;
}
@media (max-width: 767px) {
    .serik-agent-contact__layout {
        grid-template-columns: 1fr;
    }
    .serik-agent-contact__photo {
        max-width: 220px;
    }
}
</style>
