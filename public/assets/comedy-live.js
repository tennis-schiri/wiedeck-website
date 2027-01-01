/* Public comedy club directory: show only explicitly published shows and reports. */
(function(){
  'use strict';
  var english=document.documentElement.lang==='en';
  var prefix=english?'../':'';
  var root=document.getElementById('comedy-directory-groups');
  var featured=document.getElementById('comedy-featured');
  var featuredGrid=document.getElementById('comedy-featured-grid');
  if(!root||!featured||!featuredGrid)return;
  var labels={
    'Clubs & kleine Bühnen':english?'Clubs & small stages':'Clubs & kleine Bühnen',
    'Andere Bühnen & besondere Orte':english?'Other stages & venues':'Andere Bühnen & besondere Orte'
  };
  function make(tag,cls,text){
    var node=document.createElement(tag);if(cls)node.className=cls;
    if(text!==undefined)node.textContent=String(text);return node;
  }
  function venueRating(club){
    var block=make('div','comedy-venue-rating');
    var scores=club.ratings||{};
    var fields={score_location:english?'Location':'Location',score_ambience:english?'Atmosphere':'Atmosphäre',score_service:'Service',score_value:english?'Value':'Preis-Leistung'};
    var items=make('dl','comedy-rating-grid');
    Object.keys(fields).forEach(function(key){
      var score=Number(scores[key]);
      if(!Number.isInteger(score)||score<1||score>5)return;
      items.append(make('dt','',fields[key]));
      var value=make('dd','');
      var stars=make('span','comedy-rating-stars','★'.repeat(score)+'☆'.repeat(5-score));
      stars.setAttribute('aria-hidden','true');
      value.append(stars,make('span','comedy-rating-number',score+'/5'));
      items.append(value);
    });
    if(items.childElementCount)block.append(items);
    else block.append(make('span','comedy-rating-unrated',english?'Not rated yet':'Noch nicht bewertet'));
    if(club.rating_retrospective===true){
      var retroLabel=english?'Retrospective rating (visit date unknown)':'Rückblickende Bewertung (Besuchsdatum unbekannt)';
      if(typeof club.assessment_date==='string'&&/^\d{4}-\d{2}-\d{2}$/.test(club.assessment_date)){
        var date=club.assessment_date;retroLabel+=' · '+(english?'Rated: '+date:'Bewertet: '+date.slice(8)+'.'+date.slice(5,7)+'.'+date.slice(0,4));
      }
      block.append(make('p','comedy-place-meta',retroLabel));
      if(club.rating_verdict)block.append(make('p','comedy-place-meta',club.rating_verdict));
    }
    var badges=make('div','comedy-rating-badges');
    if(club.repeat_visit===true)badges.append(make('span','',english?'Visited more than once':'Mehrfach besucht'));
    var answers={Ja:english?'Yes':'Ja',Vielleicht:english?'Maybe':'Vielleicht',Nein:english?'No':'Nein'};
    if(Object.prototype.hasOwnProperty.call(answers,club.revisit))badges.append(make('span','',(english?'Would return: ':'Würde wiederkommen: ')+answers[club.revisit]));
    if(badges.childElementCount)block.append(badges);
    return block;
  }
  function url(id){return prefix+'redaktion/comedy-bericht.php?id='+encodeURIComponent(id);}
  fetch(prefix+'redaktion/comedy-feed.php',{cache:'no-store',credentials:'omit'})
    .then(function(r){if(!r.ok)throw new Error('Feed unavailable');return r.json();})
    .then(function(data){
      if(!data||!Array.isArray(data.directory)||!Array.isArray(data.reports))return;
      var reports=data.reports.filter(function(r){return r&&typeof r.id==='string'&&/^[a-z0-9-]+$/.test(r.id);});
      var clubsById=new Map(data.directory.filter(function(c){return c&&typeof c.id==='string';}).map(function(c){return [c.id,c];}));
      var top=reports.slice(0,4),topIds=new Set(top.map(function(r){return r.id;}));
      featuredGrid.replaceChildren();
      if(top.length){
        top.forEach(function(r,i){
          var card=make('article','restaurant-note');
          var artwork=make('div','restaurant-note-visual');artwork.setAttribute('aria-hidden','true');
          artwork.append(make('span','restaurant-note-number',String(i+1).padStart(2,'0')+' / '+String(top.length).padStart(2,'0')),
            make('span','restaurant-note-city',r.city||''),make('span','restaurant-note-glyph',(r.name||'?').charAt(0)));
          var body=make('div','restaurant-note-content');
          body.append(make('span','restaurant-note-type',labels[r.category]||r.category||'Comedy'),make('h5','',r.name||''));
          var date=typeof r.show_date==='string' && /^\d{4}-\d{2}-\d{2}$/.test(r.show_date)
            ?(english?r.show_date:r.show_date.slice(8)+'.'+r.show_date.slice(5,7)+'.'+r.show_date.slice(0,4)):'';
          if(date)body.append(make('p','', (english?'Last show: ':'Letzte Show: ')+date));
          if(clubsById.has(r.id))body.append(venueRating(clubsById.get(r.id)));
          var actions=make('div','restaurant-note-actions');
          var link=make('a','',english?'Read my report ↗':'Meinen Bericht lesen ↗');link.href=url(r.id);
          actions.append(link);body.append(actions);card.append(artwork,body);featuredGrid.append(card);
        });featured.hidden=false;
      }else featured.hidden=true;
      // Only public appearances affect the public statistics; private drafts never leak.
      var groups=new Map();
      data.directory.forEach(function(r){
        if(!r||typeof r.id!=='string'||!/^[-a-z0-9]+$/.test(r.id)||!r.name||!r.category||topIds.has(r.id))return;
        var category=r.category;
        if(!groups.has(category))groups.set(category,[]);
        groups.get(category).push(r);
      });
      root.replaceChildren();
      groups.forEach(function(clubs,category){
        var group=make('section','comedy-group');group.dataset.category=category;
        group.append(make('h3','',labels[category]||category));
        var list=make('ul','');
        clubs.forEach(function(club){
          var li=make('li','comedy-place');li.id=club.id;
          li.append(make('strong','',club.name));
          var meta=make('span','comedy-place-meta',club.city||'');
          var shows=Number(club.show_count)||0,comedians=Number(club.comedians_count)||0;
          if(shows>0){
            meta.textContent+=(meta.textContent?' · ':'')+
              shows+' '+(english?(shows===1?'show':'shows'):(shows===1?'Besuch':'Besuche'))+
              ' · '+comedians+' '+(english?(comedians===1?'comedian':'comedians'):(comedians===1?'Comedian':'Comedians'));
            var link=make('a','comedy-place-link',english?'View appearances ↗':'Auftritte ansehen ↗');
            link.href=url(club.id);li.append(link);
          }
          li.append(meta,venueRating(club));list.append(li);
        });group.append(list);root.append(group);
      });
    }).catch(function(){/* Static list remains available without the editorial API. */});
})();
