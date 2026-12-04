@extends('layouts.app')
@section('title', $p->business_name)
@section('content')
@php($open = $p->questions->where('status','open'))
<div class="row" style="justify-content:space-between"><div><h1>{{ $p->business_name }}, {{ $p->city }}</h1>
<span class="pill {{ $p->status==='published'?'ok':'' }}">{{ $p->status }}</span>
<span class="pill {{ $llm?'ok':'warn' }}">{{ $llm?'AI: Gemini':'AI off: plain wording from facts' }}</span></div>
<form method="post" action="{{ route('projects.rerun',$p) }}">@csrf<button class="btn sec sm">Re-read sources</button></form></div>
@if(session('report'))<div class="flash {{ collect(session('report'))->contains(fn($x)=>str_contains($x,'fell back')||str_contains($x,'not in any')||str_contains($x,'unavailable'))?'w':'' }}">@foreach(session('report') as $m)<div>{{ $m }}</div>@endforeach</div>@endif

<div class="card" id="questions"><h2>Questions for you @if($open->count())<span class="pill warn">{{ $open->count() }} open</span>@endif</h2>
@forelse($p->questions->sortBy(fn($q)=>$q->status==='open'?0:1) as $q)
  <div class="q {{ $q->status==='answered'?'done':'' }}">
    <b>{{ $q->prompt }}</b> @if(!$q->blocking && $q->status==='open')<span class="pill">optional</span>@endif
    @if($q->status==='open')
    <form method="post" action="{{ route('projects.answer',[$p,$q]) }}">@csrf
      @foreach($q->options ?? [] as $i=>$o)<label class="opt"><input type="radio" name="choice" value="{{ $i }}"> <span>{{ $o['label'] }}</span></label>@endforeach
      @if($q->allow_text)<input type="text" name="text" placeholder="{{ ($q->options??[]) ? 'Or type the right answer / paste a link or text' : 'Type or paste here' }}" style="margin:6px 0">@endif
      <button class="btn sm">Answer</button>
    </form>
    @else<div class="mut">Answered: {{ \Illuminate\Support\Str::limit($q->answer, 160) }}</div>@endif
  </div>
@empty<p class="mut">Nothing to ask right now.</p>@endforelse</div>

<div class="card"><h2>Sources</h2><table><tr><th>Type</th><th>Source</th><th>Status</th></tr>
@foreach($p->sources->where('type','!=','search_result') as $s)
<tr><td>{{ $s->type }}</td><td>{{ $s->url ?: $s->label }}@if($s->status_note)<div class="ev">{{ $s->status_note }}</div>@endif</td>
<td><span class="pill {{ in_array($s->status,['ok'])?'ok':(in_array($s->status,['blocked','error'])?'bad':'warn') }}">{{ $s->status }}</span></td></tr>
@endforeach
@php($sr=$p->sources->where('type','search_result'))
@if($sr->count())<tr><td>web search</td><td>{{ $sr->count() }} candidates found (not used until you confirm which one is yours)</td><td><span class="pill">candidates</span></td></tr>@endif
</table></div>

<div class="card" id="facts"><h2>Facts I will use <small>(every one links to its source quote)</small></h2>
<table><tr><th>Kind</th><th>Value</th><th>From</th><th></th></tr>
@foreach($p->facts->whereIn('status',['confirmed','conflict'])->sortBy('key') as $f)
<tr><td>{{ $f->key }}</td><td>{{ $f->value }} @if($f->status==='conflict')<span class="pill warn">waiting for your answer</span>@endif</td>
<td class="ev">{{ $f->origin==='user' ? 'you' : ($f->source ? ($f->source->url ?: $f->source->label) : '') }}@if($f->origin!=='user' && $f->evidence && $f->evidence!==$f->value)<br>"{{ \Illuminate\Support\Str::limit($f->evidence,110) }}"@endif</td>
<td>@if($f->status==='confirmed')<form method="post" action="{{ route('projects.dropFact',[$p,$f]) }}">@csrf<button class="btn danger sm">Remove</button></form>@endif</td></tr>
@endforeach</table></div>

<div class="card" id="site"><h2>Website</h2>
<div class="row"><form method="post" action="{{ route('projects.generate',$p) }}">@csrf<button class="btn">{{ $p->sections->count()?'Regenerate everything':'Generate website' }}</button></form>
@if($open->where('blocking',true)->count())<small class="mut">{{ $open->where('blocking',true)->count() }} open question(s): anything unresolved is left off the site.</small>@endif</div>
@if($p->sections->count())
<div class="row" style="margin:12px 0"><a class="btn sec" target="_blank" href="{{ route('projects.preview',$p) }}">Preview</a>
@if($p->status==='published')<a class="btn sec" target="_blank" href="{{ url('/s/'.$p->slug) }}">Open public site</a>
<form method="post" action="{{ route('projects.unpublish',$p) }}">@csrf<button class="btn danger">Unpublish</button></form>
@else<form method="post" action="{{ route('projects.publish',$p) }}">@csrf<button class="btn">Publish to public URL</button></form>@endif</div>
@if($p->status==='published')<p>Public URL: <a href="{{ url('/s/'.$p->slug) }}">{{ url('/s/'.$p->slug) }}</a></p>@endif
@foreach(['hero','about','services'] as $k)@php($sec=$p->sections->firstWhere('key',$k))@continue(!$sec)
<h3>{{ ucfirst($k) }} <span class="pill">v{{ $sec->version }} · {{ $sec->edited_by }}</span></h3>
<form method="post" action="{{ route('projects.saveSection',[$p,$k]) }}">@csrf
@if($k==='hero')<label>Headline</label><input type="text" name="headline" value="{{ $sec->content['headline']??'' }}"><label>Subheadline</label><input type="text" name="subheadline" value="{{ $sec->content['subheadline']??'' }}"><input type="hidden" name="cta" value="{{ $sec->content['cta']??'Contact us' }}">
@elseif($k==='about')<textarea name="text">{{ $sec->content['text']??'' }}</textarea>@if(!trim($sec->content['text']??''))<small class="mut">No description in your sources, so nothing was written. Add your own words if you like.</small>@endif
@else @foreach(($sec->content['items']??[]) as $i=>$it)<div class="grid2" style="margin-bottom:6px"><input type="text" name="items[{{ $i }}][name]" value="{{ $it['name'] }}"><input type="text" name="items[{{ $i }}][description]" value="{{ $it['description'] }}" placeholder="description"></div>@endforeach
@if(!count($sec->content['items']??[]))<small class="mut">No services or price list found in your sources.</small>@endif @endif
<div class="row" style="margin-top:8px"><button class="btn sm">Save edit</button></div></form>
<form method="post" action="{{ route('projects.regenSection',[$p,$k]) }}" class="row" style="margin-top:6px">@csrf<input type="text" name="hint" placeholder="Optional: how should I change it? (e.g. friendlier tone)" style="max-width:420px"><button class="btn sec sm">Regenerate this section</button></form>
@endforeach
@endif</div>
@endsection
