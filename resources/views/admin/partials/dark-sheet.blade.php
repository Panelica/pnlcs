{{-- Only on a page somebody asked to be dark: a light page is what it was before
     there was a dark one, down to the requests it makes. Screen only, so a page
     printed from the dark theme does not put light text on paper. --}}
@if (\App\Support\AdminTheme::isDark())
<link rel="stylesheet" href="{{ \App\Support\AdminTheme::darkSheet() }}" id="admin-dark-sheet" media="screen">
@endif
