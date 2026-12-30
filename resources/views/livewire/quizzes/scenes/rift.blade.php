{{-- A plain drawing of the League map: yours bottom left, theirs top right. Our own shapes, not Riot's art. --}}
<svg viewBox="0 0 100 100" class="w-full h-full" aria-hidden="true">
    <rect width="100" height="100" fill="#16211b"/>
    <path d="M10 20 Q50 42 90 80 L80 90 Q42 58 20 10Z" fill="#1d3a48"/>
    <g fill="none" stroke="#3b4a3c" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><path d="M10 88V16Q10 10 16 10H88"/><path d="M12 88H84Q90 88 90 82V12"/><path d="M12 88 88 12"/></g>
    <circle cx="31" cy="30" r="6" fill="#142d39"/><circle cx="69" cy="72" r="6" fill="#142d39"/>
    <g fill="#223329"><circle cx="27" cy="52" r="4"/><circle cx="46" cy="76" r="4"/><circle cx="54" cy="24" r="4"/><circle cx="74" cy="47" r="4"/></g>
    <circle cx="8" cy="92" r="15" fill="{{ $info['color'] }}" fill-opacity=".28"/><circle cx="92" cy="8" r="15" fill="#E5534B" fill-opacity=".25"/>
    <g fill="{{ $info['color'] }}"><rect x="8.7" y="58.7" width="2.6" height="2.6" rx=".5" fill-opacity=".7"/><rect x="32.7" y="64.7" width="2.6" height="2.6" rx=".5" fill-opacity=".7"/><rect x="38.7" y="86.7" width="2.6" height="2.6" rx=".5" fill-opacity=".7"/></g>
    <g fill="#E5534B"><rect x="58.7" y="8.7" width="2.6" height="2.6" rx=".5" fill-opacity=".7"/><rect x="64.7" y="32.7" width="2.6" height="2.6" rx=".5" fill-opacity=".7"/><rect x="88.7" y="38.7" width="2.6" height="2.6" rx=".5" fill-opacity=".7"/></g>
</svg>
