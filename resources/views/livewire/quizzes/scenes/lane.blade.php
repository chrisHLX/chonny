{{-- One lane up close: your tower left, theirs right, the way to the rest of the map above. --}}
<svg viewBox="0 0 100 100" class="w-full h-full" aria-hidden="true">
    <rect width="100" height="100" fill="#16211b"/>
    <path d="M40 0H60L56 42H44Z" fill="#1d3a48"/>
    <path d="M0 42H100V70H0Z" fill="#33402f"/>
    <g fill="#223329"><ellipse cx="26" cy="30" rx="11" ry="5"/><ellipse cx="76" cy="33" rx="11" ry="5"/><ellipse cx="58" cy="80" rx="13" ry="5"/></g>
    <circle cx="4" cy="96" r="22" fill="{{ $info['color'] }}" fill-opacity=".25"/>
    <rect x="6" y="50" width="7" height="12" rx="1.5" fill="{{ $info['color'] }}"/><rect x="90" y="50" width="7" height="12" rx="1.5" fill="#E5534B"/>
    <g fill="{{ $info['color'] }}"><circle cx="56" cy="50" r="1.4"/><circle cx="58" cy="56" r="1.4"/><circle cx="56" cy="62" r="1.4"/></g>
    <g fill="#E5534B"><circle cx="64" cy="51" r="1.4"/><circle cx="66" cy="57" r="1.4"/></g>
    <path class="quiz-dash" d="M50 42V24" stroke="#fff" stroke-opacity=".35" stroke-width="1" fill="none"/>
</svg>
