<section class="location-label-box">
    <h1>KODE PALLET FISIK</h1>
    <strong class="location-label-code">{{ $palletCode }}</strong>
    @if(!empty($palletDescription))<p>{{ $palletDescription }}</p>@endif
</section>
<section class="location-label-box">
    <h2>{{ $locationTitle ?? 'LOKASI PALLET' }}</h2>
    <strong class="location-label-position">{{ $locationCode }}</strong>
</section>
