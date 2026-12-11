@extends('legal.layout')

@php
    $tr = $legalLocale === 'tr';
    $metaLocale = isset($meta[$legalLocale]) ? $legalLocale : (isset($meta['en']) ? 'en' : 'tr');
@endphp

@section('legal-title', $meta[$metaLocale][0])
@section('legal-description', $meta[$metaLocale][1])

@section('legal-content')
    <div class="legal-crumb">
        <a href="{{ route('legal.index') }}">{{ $tr ? 'Yasal Belgeler' : 'Legal' }}</a>
        &rsaquo; {{ $meta[$metaLocale][0] }}
    </div>

    <div class="legal-head">
        <h1>{{ $meta[$metaLocale][0] }}</h1>
        <p>{{ $meta[$metaLocale][1] }}</p>
    </div>

    <div class="legal-grid">
        <nav class="legal-side">
            <p class="legal-side-title">{{ $tr ? 'DİĞER BELGELER' : 'ALL DOCUMENTS' }}</p>
            @foreach($documents as $slug => $doc)
                <a href="{{ route('legal.show', $slug) }}" class="{{ $slug === $document ? 'is-active' : '' }}">
                    {{ ($doc[$legalLocale] ?? $doc['en'] ?? $doc['tr'])[0] }}
                </a>
            @endforeach
        </nav>

        <article class="legal-body">
            @include($body)

            <p class="legal-meta">
                {{ $tr ? 'Yürürlük tarihi' : 'Effective date' }}:
                {{ \Carbon\Carbon::parse($revised)->translatedFormat($tr ? 'd F Y' : 'F j, Y') }} &middot;
                {{ $company['name'] }} &middot;
                <a href="mailto:{{ $company['email'] }}">{{ $company['email'] }}</a>
            </p>
        </article>
    </div>
@endsection
