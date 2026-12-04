@php
$themes=['teal'=>['#0f766e','#ecfdf5'],'blue'=>['#1d4ed8','#eff6ff'],'rose'=>['#be123c','#fff1f2'],'amber'=>['#b45309','#fffbeb']];
[$c1,$c2]=$themes[$p->theme]??$themes['teal'];
$h=$s['hero']??[]; $about=trim($s['about']['text']??''); $items=$s['services']['items']??[];
$prices=collect($b['services'])->mapWithKeys(fn($x)=>[mb_strtolower($x['name'])=>$x['price']]);
@endphp
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>{{ $p->business_name }}, {{ $p->city }}</title>
<meta name="description" content="{{ \Illuminate\Support\Str::limit($h['subheadline']??$p->business_name,150) }}">
<style>
body{margin:0;font:17px/1.65 Georgia,'Times New Roman',serif;color:#1f2933;background:#fff}
.w{max-width:880px;margin:0 auto;padding:0 22px}
.hero{background:{{ $c2 }};padding:84px 0 70px;border-bottom:4px solid {{ $c1 }}}
.hero h1{font-size:46px;line-height:1.12;margin:0 0 14px;color:{{ $c1 }}}.hero p{font-size:21px;margin:0 0 26px;max-width:640px}
.btn{display:inline-block;background:{{ $c1 }};color:#fff;padding:12px 26px;border-radius:8px;text-decoration:none;font-family:system-ui,sans-serif;font-weight:600}
section{padding:46px 0;border-bottom:1px solid #eee}h2{font:700 26px system-ui,sans-serif;margin:0 0 18px;color:{{ $c1 }}}
.sv{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:14px}.sv>div{border:1px solid #e5e7eb;border-radius:10px;padding:14px 16px}
.sv b{font-family:system-ui,sans-serif}.pr{color:{{ $c1 }};font-weight:700;font-family:system-ui,sans-serif}
.gal{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:10px}.gal img{width:100%;height:190px;object-fit:cover;border-radius:10px}
footer{padding:26px 0;color:#667085;font:13px system-ui,sans-serif}.k{font-family:system-ui,sans-serif}
</style></head><body>
<div class="hero"><div class="w"><h1>{{ $h['headline']??$p->business_name }}</h1>
@if(!empty($h['subheadline']))<p>{{ $h['subheadline'] }}</p>@endif
@if($b['phones'])<a class="btn" href="tel:{{ preg_replace('/[^+\d]/','',$b['phones'][0]) }}">{{ $h['cta']??'Contact us' }}</a>@elseif($b['emails'])<a class="btn" href="mailto:{{ $b['emails'][0] }}">{{ $h['cta']??'Contact us' }}</a>@endif</div></div>
@if($about)<section><div class="w"><h2>About us</h2>@foreach(preg_split("/\n{2,}/",$about) as $para)<p>{{ $para }}</p>@endforeach</div></section>@endif
@if(count($items))<section><div class="w"><h2>What we offer</h2><div class="sv">@foreach($items as $it)<div><b>{{ $it['name'] }}</b>@if($pr=$prices[mb_strtolower($it['name'])]??null)<div class="pr">{{ $pr }}</div>@endif @if(!empty($it['description']))<div>{{ $it['description'] }}</div>@endif</div>@endforeach</div></div></section>@endif
@php($photos=$p->sources()->where('type','file')->where('meta->photo',true)->get())
@if($photos->count())<section><div class="w"><h2>Gallery</h2><div class="gal">@foreach($photos as $ph)<img src="{{ route('projects.photo',[$p,$ph]) }}" alt="{{ $p->business_name }}">@endforeach</div></div></section>@endif
@if($b['phones']||$b['emails']||$b['addresses']||$b['hours']||$b['social'])
<section><div class="w k"><h2>Visit or contact us</h2>
@foreach($b['addresses'] as $x)<p><b>Address</b><br>{{ $x }}</p>@endforeach
@foreach($b['phones'] as $x)<p><b>Phone</b><br><a href="tel:{{ preg_replace('/[^+\d]/','',$x) }}">{{ $x }}</a></p>@endforeach
@foreach($b['emails'] as $x)<p><b>Email</b><br><a href="mailto:{{ $x }}">{{ $x }}</a></p>@endforeach
@foreach($b['hours'] as $x)<p><b>Hours</b><br>{{ $x }}</p>@endforeach
@foreach($b['social'] as $x)<p><b>Find us online</b><br><a href="{{ $x }}" rel="nofollow noopener">{{ parse_url($x,PHP_URL_HOST) }}{{ rtrim(parse_url($x,PHP_URL_PATH)??'','/') }}</a></p>@endforeach
</div></section>@endif
<footer><div class="w">© {{ $p->business_name }}, {{ $p->city }}. Details on this page come from sources confirmed by the owner.</div></footer>
</body></html>
