{{-- The signer's signature above a line, with their name and title, and the seal beside it, for the PDFs (Branding::signing()). Inline CSS only, which is all dompdf draws. --}}
<table style="width: 100%; border-collapse: collapse; margin: 0;">
    <tr>
        <td style="border: none; padding: 0; width: auto; vertical-align: bottom;">
            @if ($signing['signature'])
                <img src="{{ $signing['signature'] }}" alt="" style="height: 26pt; max-width: 50mm;">
            @endif
            <div style="border-top: 0.75pt solid #131e1a; padding-top: 2pt; margin-right: 8mm; color: #4c5e56;">
                @if ($signing['name'])
                    <span style="color: #131e1a; font-weight: bold;">{{ $signing['name'] }}</span><br>
                @endif
                {{ $signing['title'] }}
            </div>
        </td>
        @if ($signing['seal'])
            <td style="border: none; padding: 0; width: 22mm; vertical-align: bottom;">
                <img src="{{ $signing['seal'] }}" alt="" style="height: 20mm; max-width: 22mm;">
            </td>
        @endif
    </tr>
</table>
