@php
    $tipsReferer = (string) request()->headers->get('referer', '');
    $isTipsSellingPage = request()->is('tips-for-home-selling')
        || str_contains($tipsReferer, '/tips-for-home-selling');
    // Unsplash full originals are ~1MB each; request a compressed crop for guide art.
    $guideImg = static function (string $photoId): string {
        return 'https://images.unsplash.com/' . $photoId . '?auto=format&fit=crop&w=900&q=70';
    };
@endphp

@if ($isTipsSellingPage)
<style>



/* hero */

.hero{
        padding-top: 100px !important;
    padding:80px 20px;
    text-align:center;
    background:#f5f5f5;
}

.hero h1,
.hero h2.hero-heading{
    font-size:40px;
    margin-bottom:10px;
}

.hero p{
    max-width:800px;
    margin:auto;
}


/* guide blocks */

.guide-block{
    display:flex;
    min-height:450px;
}

.guide-block.reverse{
    flex-direction:row-reverse;
}

.guide-image,
.guide-content{
    width:50%;
}

.guide-image img{
    width:100%;
    height:100%;
    object-fit:cover;
}

.guide-content{
    padding:60px;
    display:flex;
    flex-direction:column;
    justify-content:center;
}

.guide-content h2{
    margin-bottom:20px;
    font-size:28px;
}

.guide-content ul{
    padding-left:20px;
}

.guide-content li{
    margin-bottom:8px;
}

/* responsive */

@media(max-width:900px){

.guide-block{
    flex-direction:column;
}

.guide-block.reverse{
    flex-direction:column;
}

.guide-image,
.guide-content{
    width:100%;
}

}

</style>



<!-- HERO -->
<div id="formSecond">
<section class="hero  pt-0 flat-testimonial-v3 wow fadeInUpSmall">

<h2 class="hero-heading">The Ultimate Guide and Tips for Selling a House in Ontario</h2>

<p>
Selling a property in Ontario in 2026 requires a smart data-driven approach. With more homes for sale and careful buyers, having a clear plan to sell your house is more important than ever. Here, Serik Realty provides you with simple tips to sell your house with confidence in today’s competitive market.
</p>

</section>



<!-- STEP 1 -->

<section class="guide-block  pt-0 flat-testimonial-v3 wow fadeInUpSmall">

<div class="guide-image">
<img src="{{ $guideImg('photo-1560518883-ce09059eeffa') }}" width="900" height="600" decoding="async" loading="lazy" alt="{{ __('Home selling guide illustration: Understand the Ontario Real Estate Market') }}">
</div>

<div class="guide-content">

<h2>Understand the Ontario Real Estate Market</h2>

<p>
Ontario’s housing market is changing, creating new opportunities for both sellers and buyers. For example, a temporary <a href="https://news.ontario.ca/en/release/1007212/ontario-expanding-hst-rebate-to-lower-the-cost-of-new-homes-in-partnership-with-the-federal-government">HST rebate</a> expansion allows buyers to save up to $130,000 on homes valued up to $1.5 million.

</p>

<p>
This also means a full rebate for homes up to $1 million for agreements signed between April 1, 2026, and March 31, 2027. These new rules increase affordability and attract more prospective buyers. Therefore, your listing will be in a market where special offers help drive demand.
</p>

</div>

</section>



<!-- STEP 2 -->

<section class="guide-block reverse  pt-0 flat-testimonial-v3 wow fadeInUpSmall">

<div class="guide-image">
<img src="{{ $guideImg('photo-1560448204-e02f11c3d0e2') }}" width="900" height="600" decoding="async" loading="lazy" alt="{{ __('Home selling guide illustration: Why Selling at the Right Time Matters') }}">
</div>

<div class="guide-content">

<h2>Why Selling at the Right Time Matters</h2>

<p>
The timing of your listing is a critical factor in your success. To maximize profits, it is important to review the latest seasonal data. For instance, recent data indicates that the week of April 12–18 is the best time to put your home on the market this year.

</p>

<p>
As a result, sellers who list during this peak spring week can earn about $5,300 more than average. In the GTA, however, peak interest often starts in late February. Finally, listing early helps you attract motivated buyers before the market becomes saturated.
</p>

</div>

</section>



<!-- STEP 3 -->

<section class="guide-block  pt-0 flat-testimonial-v3 wow fadeInUpSmall">

<div class="guide-image">
<img src="{{ $guideImg('photo-1507089947368-19c1da9775ae') }}" width="900" height="600" decoding="async" loading="lazy" alt="{{ __('Home selling guide illustration: Understand Buyer Preferences') }}">
</div>

<div class="guide-content">

<h2>Understand Buyer Preferences </h2>

<p>
Most buyers in 2026 seek move-in-ready and energy-efficient homes. Modern upgrades will make your house stand out. For example, current trends show that families now want homes with EV charging stations and smart storage solutions, such as walk-in pantries.


</p>
<p>

You should also stage your home for the "hybrid professional." Also, ensure your listing highlights a clear and open floor plan with a functional office nook. Mentioning high-speed fiber connectivity can be a major win for potential buyers.

</p>

 

</div>

</section>



<!-- STEP 4 -->

<section class="guide-block reverse  pt-0 flat-testimonial-v3 wow fadeInUpSmall">

<div class="guide-image">
<img src="{{ $guideImg('photo-1600585154340-be6161a56a0c') }}" width="900" height="600" decoding="async" loading="lazy" alt="{{ __('Home selling guide illustration: Set the Right Price to Sell Your Home Quickly') }}">
</div>

<div class="guide-content">

<h2>Set the Right Price to Sell Your Home Quickly</h2>

<p>
Setting the right price is one of the best tips for selling a house fast. To do this, you must focus on current neighborhood data rather than just active listings. For example, market analysis warns that homes priced even 3 –5% above market value often take much longer to sell.

</p>
<p>

However, a price based on a Comparative Market Analysis (CMA) will help your listing stand out immediately. On the other hand, overpricing is the quickest way to make a listing go stagnant. You can use a home valuation calculator to find out what your property is worth today. Further, your real estate agent will use actual sales data from the last 30 days to find your pricing "sweet spot."

</p>


</div>

</section>



<!-- STEP 5 -->

<section class="guide-block   pt-0 flat-testimonial-v3 wow fadeInUpSmall">

<div class="guide-image">
<img src="{{ $guideImg('photo-1560185007-c5ca9d2c014d') }}" width="900" height="600" decoding="async" loading="lazy" alt="{{ __('Home selling guide illustration: Preparation Tips for Selling a House Effectively') }}">
</div>

<div class="guide-content">

<h2>Preparation Tips for Selling a House Effectively</h2>

<p>
A few simple updates can boost your home's value. Focus on high-return cosmetic fixes, such as neutral paint (greige or soft white). Then, handle small repairs so buyers see a home that feels modern and fresh.


</p>

<p>
In addition, you should deep-clean every room and update the hardware to matte black or brushed gold. You can use 3000K LED lighting to make your floor plan look bright and open. You can enhance your digital curb appeal with 3D Matterport tours and drone footage. This will help win potential buyers who are searching on their smartphones.
</p>

</div>

</section>



<!-- STEP 6 -->

<section class="guide-block reverse   pt-0 flat-testimonial-v3 wow fadeInUpSmall">

<div class="guide-image">
<img src="{{ $guideImg('photo-1554224155-6726b3ff858f') }}" width="900" height="600" decoding="async" loading="lazy" alt="{{ __('Home selling guide illustration: Schedule Proactive Home Inspections') }}">
</div>

<div class="guide-content">

<h2>Schedule Proactive Home Inspections</h2>

<p>
Do not wait until the last minute for a home inspection. Instead, schedule a pre-listing inspection to identify minor plumbing or electrical issues. In fact, 55% of the inspection market is driven by sellers who handle repairs early to avoid delays.


</p>

<p>
As a result, you can fix problems before potential buyers ever see them. Addressing issues early is a very important part of building trust during negotiations. Therefore, ensure a smooth path to your closing date by removing these common barriers.
</p>

</div>

</section>



<!-- STEP 7 -->

<section class="guide-block   pt-0 flat-testimonial-v3 wow fadeInUpSmall">

<div class="guide-image">
<img src="{{ $guideImg('photo-1560520031-3a4dc4e9de0c') }}" width="900" height="600" decoding="async" loading="lazy" alt="{{ __('Home selling guide illustration: Build a Marketing Strategy That Sells') }}">
</div>

<div class="guide-content">

<h2>Build a Marketing Strategy That Sells</h2>

<p>
A smart marketing strategy is key to getting your house noticed. At Serik Realty, we target specific demographics in Ontario, such as first-time buyers and growing families. Then, we place your listing on the top websites and social media platforms where the target audience is most active.


</p>

<p>
This targeted approach drives more traffic to your listing and secures more showings from serious buyers. Finally, we handle the hard work so the process of selling your home feels simple.
</p>

</div>

</section>



<!-- STEP 8 -->

<section class="guide-block reverse   pt-0 flat-testimonial-v3 wow fadeInUpSmall">

<div class="guide-image">
<img src="{{ $guideImg('photo-1556740749-887f6717d7e4') }}" width="900" height="600" decoding="async" loading="lazy" alt="{{ __('Home selling guide illustration: Work With a Trusted Real Estate Agent') }}">
</div>

<div class="guide-content">

<h2>Work With a Trusted Real Estate Agent</h2>

<p>
A trusted real estate agent saves your valuable time by handling every complex detail of the Ontario market. Our expert team answers late-night calls and plans all the showings. 

</p>
<p>
 
Further, our team ensures that all contracts are perfect so your closing date proceeds without delay. While we handle the legal details, you can use a <a href="{{ url('/mortgage-calculator') }}">mortgage calculator</a> to plan for your next dream home.
</p>



</div>

</section>



<!-- STEP 9 -->

<section class="guide-block   pt-0 flat-testimonial-v3 wow fadeInUpSmall">

<div class="guide-image">
<img src="{{ $guideImg('photo-1560518883-ce09059eeffa') }}" width="900" height="600" decoding="async" loading="lazy" alt="{{ __('Home selling guide illustration: Your Quick Pre-Showing Checklist') }}">
</div>

<div class="guide-content">

<h2>Your Quick Pre-Showing Checklist</h2>

<p>
Getting ready for a showing is easy with a checklist. Here is a simple checklist to help you make a great first impression:
</p>




<ul>
<li><b>Declutter:</b> Clear surfaces to make rooms feel larger</li>
<li><b>Depersonalize:</b> Remove family photos to help buyers focus.</li>
<li><b>Fix Minor Issues:</b> Patch small holes and replace light bulbs.</li>
<li><b>Boost Curb Appeal:</b> Mow the lawn and trim the bushes.</li>
<li><b>Secure Valuables:</b> Lock up important papers and jewelry.</li>
</ul>

</div>

</section>



<!-- FINAL -->

<section class="hero   pt-0 flat-testimonial-v3 wow fadeInUpSmall">

<h2>Ready to Sell? Let Serik Realty Guide You</h2>

<p>
To sell a house in a changing Ontario market can feel very overwhelming. However, you do not have to go through this alone. Let us handle the details so you have less to worry about. Our local knowledge helps you get top dollar for your home fast.

</p>
<p>

We invite you to <a href="{{ url('/contact-us') }}">book a free consultation</a> with Serik Realty. We will answer your questions and build a plan that works for you. So, you can focus on your move while we handle the sale.
</p>

</section>
</div>
@else
<section class="flat-section pt-0 flat-testimonial-v3 wow fadeInUpSmall" data-wow-delay=".6s" data-wow-duration="2000ms" id="formMain">
    <div class="container">
        <div class="row">
            <div class="col-lg-5">
                <div class="box-test-left">
                    <div class="img-style">
                        @if($shortcode->background_image)
                            {{ RvMedia::image($shortcode->background_image, $shortcode->title) }}
                        @endif
                        @if($shortcode->subtitle || $shortcode->title)
                            <div class="title">
                               
                                @if($shortcode->title)
                                    <h2 class="section-title fw-6 text-white">
                                        {{ $shortcode->title }}
                                    </h2>
                                @endif
                                 @if($shortcode->subtitle)
                                    <div class="text-subtitle text-primary">{!! BaseHelper::clean($shortcode->subtitle) !!}</div>
                                @endif
                            </div>
                        @endif
                    </div>
                    <div class="content-box">
                        @if($shortcode->description)
                            <p class="body-2 text-white">{!! BaseHelper::clean($shortcode->description) !!}</p>
                        @endif
                        @if($shortcode->button_label && $shortcode->button_url)
                            <a href="{{ $shortcode->button_url }}" class="tf-btn primary size-1">{{ $shortcode->button_label }}</a>
                        @endif
                    </div>
                </div>
            </div>
            <div class="col-lg-7">
                <div class="box-test-right">
                    <div
                        class="swiper tf-sw-testimonial"
                        data-preview-lg="1"
                        data-preview-md="1"
                        data-preview-sm="1"
                        data-space="30"
                        {!! Theme::partial('shortcode-slider-attributes', compact('shortcode')) !!}
                    >
                        <div class="swiper-wrapper">
                            @foreach ($testimonials as $testimonial)
                                <div class="swiper-slide">
                                    <div class="box-tes-item-v2">
                                        @include(Theme::getThemeNamespace('partials.shortcodes.testimonials.partials.content'), ['style' => 4])
                                    </div>
                                </div>
                            @endforeach
                        </div>
                        <div class="sw-pagination sw-pagination-testimonial"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>
@endif
