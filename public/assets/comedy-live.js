/* Public comedy venue ratings; show history stays in the editorial area. */
(function(){
  'use strict';
  var english=document.documentElement.lang==='en';
  var prefix=english?'../':'';
  var grid=document.getElementById('comedy-directory-groups');
  var featured=document.getElementById('comedy-featured');
  var featuredGrid=document.getElementById('comedy-featured-grid');
  if(!grid||!featured||!featuredGrid)return;
  var labels={score_location:'Location',score_ambience:english?'Atmosphere':'Atmosphäre',score_service:'Service',score_value:english?'Value':'Preis-Leistung'};
  var returnLabels=english?{Ja:'Yes',Vielleicht:'Maybe',Nein:'No'}:{Ja:'Ja',Vielleicht:'Vielleicht',Nein:'Nein'};
  function make(tag,cls,text){var el=document.createElement(tag);if(cls)el.className=cls;if(text!==undefined)el.textContent=String(text);return el;}
  function addressLabel(c){return typeof c.address==='string'&&c.address.trim()?c.address:(english?'Address not confirmed':'Adresse noch offen');}
  function validScore(v){return typeof v==='number'&&Number.isInteger(v)&&v>=1&&v<=5;}
  function scoresFor(c){return Object.keys(labels).filter(function(k){return validScore((c.ratings||{})[k]);});}
  function cityLabel(city){return english?({'Köln':'Cologne','Prag':'Prague'}[city]||city):city;}
  function rating(c){
    var block=make('div','restaurant-rating-summary');
    var scores=c.ratings||{},keys=scoresFor(c);
    if(keys.length){
      var avg=keys.map(function(k){return scores[k];}).reduce(function(a,b){return a+b;},0)/keys.length;
      block.append(make('p','restaurant-rating-average',avg.toLocaleString(english?'en':'de-DE',{minimumFractionDigits:1,maximumFractionDigits:1})+' / 5 ★'));
      var list=make('dl','restaurant-stars');
      keys.forEach(function(k){var n=scores[k],dd=make('dd');var stars=make('span','restaurant-star-symbols','★'.repeat(n)+'☆'.repeat(5-n));stars.setAttribute('aria-hidden','true');dd.append(stars,make('span','',n+'/5'));list.append(make('dt','',labels[k]),dd);});
      block.append(list);
    }
    if(c.rating_retrospective===true){
      var retro=english?'Retrospective rating (visit date unknown)':'Rückblickende Bewertung (Besuchsdatum unbekannt)';
      if(typeof c.assessment_date==='string'&&/^\d{4}-\d{2}-\d{2}$/.test(c.assessment_date)){
        var date=c.assessment_date;retro+=' · '+(english?'Rated: '+date:'Bewertet: '+date.slice(8)+'.'+date.slice(5,7)+'.'+date.slice(0,4));
      }
      block.append(make('p','restaurant-rating-meta',retro));
      if(c.rating_verdict)block.append(make('p','restaurant-rating-meta',c.rating_verdict));
    }
    var details=[];if(c.repeat_visit===true)details.push(english?'Visited more than once':'Mehrfach besucht');
    if(Object.prototype.hasOwnProperty.call(returnLabels,c.revisit))details.push((english?'Would return: ':'Wieder hingehen: ')+returnLabels[c.revisit]);
    if(details.length)block.append(make('p','restaurant-rating-meta',details.join(' · ')));
    return block;
  }
  function openAnchor(){
    var id=location.hash.slice(1);if(!/^[-a-z0-9]+$/.test(id))return;
    var li=document.getElementById(id);if(!li||!grid.contains(li))return;
    var group=li.closest('details');if(group)group.open=true;
    li.scrollIntoView({block:'nearest'});
  }
  window.addEventListener('hashchange',openAnchor);openAnchor();
  fetch(prefix+'redaktion/comedy-feed.php',{cache:'no-store',credentials:'omit'})
    .then(function(r){if(!r.ok)throw new Error('Feed unavailable');return r.json();})
    .then(function(data){
      if(!data||!Array.isArray(data.directory))return;
      var clubs=data.directory.filter(function(c){return c&&typeof c.id==='string'&&/^[-a-z0-9]+$/.test(c.id)&&c.name&&c.city;});
      var unique=new Map();clubs.forEach(function(c){unique.set(c.id,c);});clubs=Array.from(unique.values());
      // Inherit the existing city order, add newly listed cities automatically.
      var groups=new Map(Array.from(grid.querySelectorAll('details[data-city]')).map(function(group){return [group.dataset.city,[]];}));
      clubs.forEach(function(c){if(!groups.has(c.city))groups.set(c.city,[]);groups.get(c.city).push(c);});
      var openCities=new Set(Array.from(grid.querySelectorAll('details[open]')).map(function(g){return g.dataset.city;}));
      var result=document.createDocumentFragment();
      groups.forEach(function(items,city){
        if(!items.length)return;
        var group=make('details','restaurant-city');group.dataset.city=city;group.open=openCities.has(city);
        var heading=make('summary');var arrow=make('span','restaurant-city-chevron','⌄');arrow.setAttribute('aria-hidden','true');heading.append(make('span','restaurant-city-name',cityLabel(city)),make('span','restaurant-city-count',String(items.length).padStart(2,'0')),arrow);
        var list=make('ul');items.forEach(function(c){
          var li=make('li','restaurant-list-entry');li.id=c.id;
          var main=make('span','restaurant-list-entry-main');main.append(make('strong','',c.name));
          var rated=scoresFor(c).length>0;
          li.append(main,make('span','venue-address',addressLabel(c)),make('span','restaurant-list-entry-status'+(rated?' is-published':''),rated?(english?'Rated':'Bewertet'):(english?'Not rated yet':'Noch nicht bewertet')),rating(c));list.append(li);
        });group.append(heading,list);result.append(group);
      });
      grid.replaceChildren(result);
      var rated=clubs.filter(function(c){return scoresFor(c).length>0;});
      var count=document.querySelector('[data-comedy-rated-count]');if(count)count.textContent=String(rated.length);
      rated.sort(function(a,b){return String(b.rated_on||b.assessment_date||b.rating_date||'').localeCompare(String(a.rated_on||a.assessment_date||a.rating_date||''))||a.name.localeCompare(b.name);});
      var latest=rated.slice(0,4);featuredGrid.replaceChildren();
      latest.forEach(function(c,i){
        var card=make('article','restaurant-note');var visual=make('div','restaurant-note-visual');visual.setAttribute('aria-hidden','true');
        visual.append(make('span','restaurant-note-number',String(i+1).padStart(2,'0')+' / '+String(latest.length).padStart(2,'0')),make('span','restaurant-note-city',cityLabel(c.city).toLocaleUpperCase()),make('span','restaurant-note-glyph',c.name.trim().charAt(0).toLocaleUpperCase()));
        var content=make('div','restaurant-note-content');content.append(make('span','restaurant-note-type',cityLabel(c.city)),make('h5','',c.name),make('span','venue-address',addressLabel(c)),rating(c));card.append(visual,content);featuredGrid.append(card);
      });
      featured.hidden=!latest.length;openAnchor();
    }).catch(function(){/* The static, unrated directory stays visible. */});
})();
