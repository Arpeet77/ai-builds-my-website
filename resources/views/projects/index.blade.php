@extends('layouts.app')
@section('content')
<div class="card">
  <h1>Build a website from what a business owner has</h1>
  <p class="mut">Give any mix of inputs. I read what I can, search the web, and ask you whenever something is unclear or sources disagree.</p>
  @if($errors->any())<div class="flash w">{{ $errors->first() }}</div>@endif
  <form method="post" action="{{ route('projects.store') }}" enctype="multipart/form-data">@csrf
    <div class="grid2">
      <div><label>Business name</label><input type="text" name="business_name" value="{{ old('business_name') }}" required></div>
      <div><label>City</label><input type="text" name="city" value="{{ old('city') }}" required></div>
    </div>
    <label>Website and social media links <small>(one per line, optional)</small></label>
    <textarea name="links" placeholder="https://example.com&#10;https://instagram.com/yourpage">{{ old('links') }}</textarea>
    <label>Google Business / Maps listing link <small>(optional)</small></label>
    <input type="url" name="gbp_url" value="{{ old('gbp_url') }}" placeholder="https://maps.app.goo.gl/...">
    <label>Files <small>(PDF, price list as PDF/TXT/CSV, photos)</small></label>
    <input type="file" name="files[]" multiple>
    <p><button class="btn">Read sources</button> <small>Takes up to a minute while pages are fetched.</small></p>
  </form>
</div>
@if($projects->count())
<div class="card"><h2>Your sites</h2><table><tr><th>Business</th><th>Status</th><th></th></tr>
@foreach($projects as $p)<tr><td><a href="{{ route('projects.show',$p) }}">{{ $p->business_name }}, {{ $p->city }}</a></td>
<td><span class="pill {{ $p->status==='published'?'ok':'' }}">{{ $p->status }}</span></td>
<td>@if($p->status==='published')<a href="{{ url('/s/'.$p->slug) }}">/s/{{ $p->slug }}</a>@endif</td></tr>@endforeach
</table></div>@endif
@endsection
