@use('App\Support\Mail\MailBrand')
@use('App\Support\Mail\MailText')
<x-mail::layout>
    {{-- Header --}}
    <x-slot:header>
        <x-mail::header :url="MailBrand::url()">
            {{ MailBrand::name() }}
        </x-mail::header>
    </x-slot:header>

    {{-- Body. What somebody typed was made safe for the Markdown of the HTML copy (MailText), which this copy is not read as. --}}
    {!! MailText::unescape((string) $slot) !!}

    {{-- Subcopy --}}
    @isset($subcopy)
        <x-slot:subcopy>
            <x-mail::subcopy>
                {{ $subcopy }}
            </x-mail::subcopy>
        </x-slot:subcopy>
    @endisset

    {{-- Footer --}}
    <x-slot:footer>
        <x-mail::footer>
            @if ($note = MailBrand::footer())
                {{ $note }}

            @endif
            © {{ date('Y') }} {{ MailBrand::name() }}. @lang('All rights reserved.')
        </x-mail::footer>
    </x-slot:footer>
</x-mail::layout>
