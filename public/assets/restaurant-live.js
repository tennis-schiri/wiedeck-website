/* Public restaurant journal: reveal only published personal reports. */
(function(){
  'use strict';
  var root=document.documentElement;
  var english=root.lang==='en';
  fetch((english?'../':'')+'redaktion/feed.php',{credentials:'omit',cache:'no-store'})
    .then(function(response){if(!response.ok)throw new Error('Feed unavailable');return response.json();})
    .then(function(data){
      if(!data||!Array.isArray(data.reports))return;
      var labels=english?{score_meal:'Food',score_drinks:'Drinks',score_service:'Service',score_ambience:'Atmosphere',score_value:'Value',score_food:'Food & drinks (earlier rating)'}:{score_meal:'Essen',score_drinks:'Getränke',score_service:'Service',score_ambience:'Ambiente',score_value:'Preis-Leistung',score_food:'Essen & Trinken (früher)'};
      function addressLabel(id,address){
        var value=typeof address==='string'?address.trim():'';
        if(!value)return english?'Address not confirmed':'Adresse noch offen';
        if(['place-hrc-brussel','place-hrc-paris','place-hrc-innsbruck'].includes(id))value+=' · '+(english?'Closed':'Geschlossen');
        if(id==='place-hrc-stockholm')value+=' · '+(english?'Former location':'Ehemaliger Standort');
        return value;
      }
      var repeatedIds=new Set((Array.isArray(data.directory)?data.directory:[]).filter(function(v){return v&&v.repeat_visit===true;}).map(function(v){return v.id;}));
      function summary(id){
        var wrap=document.createElement('div');wrap.className='restaurant-rating-summary';
        var rating=data.ratings&&data.ratings[id];
        if(rating&&rating.scores){
          var list=document.createElement('dl');list.className='restaurant-stars';
          Object.keys(labels).forEach(function(key){
            var value=rating.scores[key];if(typeof value!=='number'||value<0||value>5||!Number.isFinite(value))return;
            var dt=document.createElement('dt');dt.textContent=labels[key];
            var dd=document.createElement('dd');
            var star=document.createElement('span');star.className='restaurant-star-symbols';star.setAttribute('aria-hidden','true');star.textContent='★'.repeat(Math.floor(value))+'☆'.repeat(5-Math.floor(value));
            var number=document.createElement('span');number.textContent=value.toLocaleString(english?'en':'de-DE',{maximumFractionDigits:1})+'/5';
            dd.append(star,number);list.append(dt,dd);
          });
          if(list.children.length){
            var scores=Object.keys(labels).map(function(key){return rating.scores[key];}).filter(function(v){return typeof v==='number'&&Number.isFinite(v)&&v>=0&&v<=5;});
            var average=document.createElement('p');average.className='restaurant-rating-average';average.textContent=(scores.reduce(function(a,b){return a+b;},0)/scores.length).toLocaleString(english?'en':'de-DE',{minimumFractionDigits:1,maximumFractionDigits:1})+' / 5 ★';wrap.append(average,list);
          }
        }
        if(rating&&rating.retrospective===true){
          var retrospective=document.createElement('p');retrospective.className='restaurant-rating-meta';
          retrospective.textContent=english?'Retrospective rating (visit date unknown)':'Rückblickende Bewertung (Besuchsdatum unbekannt)';
          if(typeof rating.assessment_date==='string'&&/^\d{4}-\d{2}-\d{2}$/.test(rating.assessment_date)){
            var date=rating.assessment_date;retrospective.textContent+=' · '+(english?'Rated: '+date:'Bewertet: '+date.slice(8)+'.'+date.slice(5,7)+'.'+date.slice(0,4));
          }
          wrap.append(retrospective);
          if(rating.verdict){var verdict=document.createElement('p');verdict.className='restaurant-rating-meta';verdict.textContent=rating.verdict;wrap.append(verdict);}
        }
        var again=data.returns&&data.returns[id];
        var details=[];if(repeatedIds.has(id))details.push(english?'Visited more than once':'Mehrfach besucht');
        var returnLabels=english?{Ja:'Yes',Vielleicht:'Maybe',Nein:'No'}:{Ja:'Ja',Vielleicht:'Vielleicht',Nein:'Nein'};
        if(Object.prototype.hasOwnProperty.call(returnLabels,again))details.push((english?'Would return: ':'Wieder hingehen: ')+returnLabels[again]);
        if(details.length){var meta=document.createElement('p');meta.className='restaurant-rating-meta';meta.textContent=details.join(' · ');wrap.append(meta);}
        return wrap;
      }
      // Keep the city lists in sync with the saved database without exposing draft reviews.
      if(Array.isArray(data.directory)){
        var directoryIds=new Set();
        var grid=document.querySelector('.restaurant-city-grid');
        var getGroup=function(city){
          var groups=Array.from(grid.querySelectorAll('details.restaurant-city'));
          var found=groups.find(function(d){return d.querySelector('.restaurant-city-name').textContent.toLocaleLowerCase()===city.toLocaleLowerCase();});
          if(found)return found;
          var details=document.createElement('details');details.className='restaurant-city';
          var summary=document.createElement('summary');
          var title=document.createElement('span');title.className='restaurant-city-name';title.textContent=city;
          var num=document.createElement('span');num.className='restaurant-city-count';
          var arrow=document.createElement('span');arrow.className='restaurant-city-chevron';arrow.setAttribute('aria-hidden','true');arrow.textContent='⌄';
          summary.append(title,num,arrow);
          details.append(summary,document.createElement('ul'));grid.append(details);return details;
        };
        data.directory.forEach(function(item){
          if(!item||typeof item.id!=='string'||!/^[a-z0-9-]+$/.test(item.id)||!item.city||!item.name)return;
          directoryIds.add(item.id);
          var target=getGroup(item.city).querySelector('ul');
          var li=document.getElementById(item.id);
          if(!li){
            li=document.createElement('li');li.className='restaurant-list-entry';li.id=item.id;
            var main=document.createElement('span');main.className='restaurant-list-entry-main';
            var title=document.createElement('strong');title.textContent=item.name;main.append(title);
            var status=document.createElement('span');status.className='restaurant-list-entry-status';status.textContent=english?'Not rated yet':'Noch nicht bewertet';
            li.append(main,status);
          }else{
            var titleNode=li.querySelector('.restaurant-list-entry-main > strong, .restaurant-list-entry-main > a');
            if(titleNode && titleNode.firstChild && titleNode.firstChild.nodeType===3)titleNode.firstChild.nodeValue=item.name+' ';
          }
          var address=li.querySelector('.venue-address');
          if(!address){address=document.createElement('span');address.className='venue-address';li.insertBefore(address,li.querySelector('.restaurant-list-entry-status'));}
          if(typeof item.address==='string')address.textContent=addressLabel(item.id,item.address);
          target.appendChild(li);
        });
        Array.from(grid.querySelectorAll('li.restaurant-list-entry')).forEach(function(li){
          if(!directoryIds.has(li.id))li.remove();
        });
        Array.from(grid.querySelectorAll('details.restaurant-city')).forEach(function(group){
          var number=group.querySelector('.restaurant-city-count');
          var length=group.querySelectorAll('li.restaurant-list-entry').length;
          if(number)number.textContent=String(length).padStart(2,'0');
          if(length===0)group.remove();
        });
      }
      var count=document.querySelector('[data-published-count]');
      if(count){
        // Count distinct published locations, including retrospective ratings without visit records.
        var publishedIds=new Set();
        [data.reports,Array.isArray(data.published)?data.published:[]].forEach(function(entries){
          entries.forEach(function(entry){if(entry&&typeof entry.id==='string'&&/^[a-z0-9-]+$/.test(entry.id))publishedIds.add(entry.id);});
        });
        Object.keys(data.ratings||{}).forEach(function(id){if(/^[a-z0-9-]+$/.test(id)&&data.ratings[id])publishedIds.add(id);});
        count.textContent=String(publishedIds.size);
      }
      var reports=data.reports.filter(function(r){return r&&typeof r.id==='string'&&/^[a-z0-9-]+$/.test(r.id);});
      // The feed contains published reports only; each restaurant appears at most once.
      var featured=document.getElementById('restaurant-journal');
      var featuredGrid=document.getElementById('restaurant-featured-grid');
      if(featured && featuredGrid && reports.length){
        featuredGrid.replaceChildren();
        reports.slice(0,4).forEach(function(r,index){
          var article=document.createElement('article');article.className='restaurant-note';
          article.id='featured-'+r.id;
          var visual=document.createElement('div');visual.className='restaurant-note-visual';visual.setAttribute('aria-hidden','true');
          var number=document.createElement('span');number.className='restaurant-note-number';
          number.textContent=String(index+1).padStart(2,'0')+' / '+String(Math.min(reports.length,4)).padStart(2,'0');
          var city=document.createElement('span');city.className='restaurant-note-city';city.textContent=String(r.city||'').toLocaleUpperCase();
          var glyph=document.createElement('span');glyph.className='restaurant-note-glyph';
          glyph.textContent=String(r.name||'?').trim().charAt(0).toLocaleUpperCase();
          visual.append(number,city,glyph);
          var content=document.createElement('div');content.className='restaurant-note-content';
          var type=document.createElement('span');type.className='restaurant-note-type';
          type.textContent=String(r.cuisine|| (english?'Personal review':'Persönlicher Bericht'));
          var title=document.createElement('h5');title.textContent=String(r.name||'');
          var info=document.createElement('p');
          var parts=[];
          if(r.visit_date && /^\d{4}-\d{2}-\d{2}$/.test(r.visit_date)){
            var a=r.visit_date.split('-');
            parts.push((english?'Last visit: ':'Letzter Besuch: ')+(english?a.join('-'):a[2]+'.'+a[1]+'.'+a[0]));
          }
          if(Number(r.visit_count)>1)parts.push(english?Number(r.visit_count)+' published visits':Number(r.visit_count)+' veröffentlichte Besuche');
          info.textContent=parts.join(' · ');
          var actions=document.createElement('div');actions.className='restaurant-note-actions';
          var link=document.createElement('a');link.href=(english?'../':'')+'redaktion/bericht.php?id='+encodeURIComponent(r.id);
          link.textContent=english?'Visit details ↗':'Besuch ansehen ↗';
          actions.append(link);
          var address=document.createElement('p');address.className='venue-address';address.textContent=addressLabel(r.id,r.address);
          content.append(type,title,address,info,summary(r.id),actions);article.append(visual,content);featuredGrid.append(article);
        });
        featured.hidden=false;
      }else if(featured){
        featured.hidden=true;
      }
      reports.forEach(function(r){
        var url=(english?'../':'')+'redaktion/bericht.php?id='+encodeURIComponent(r.id);
        var entry=document.getElementById(r.id);
        if(entry){
          var status=entry.querySelector('.restaurant-list-entry-status');
          if(status){status.textContent=data.ratings&&data.ratings[r.id]?(english?'Rated':'Bewertet'):(english?'Visit online':'Besuch online');status.classList.add('is-published');}
          var main=entry.querySelector('.restaurant-list-entry-main');
          if(main && !main.querySelector('a[href*="bericht.php"]')){
            var a=document.createElement('a');a.href=url;a.className='restaurant-entry-report';
            a.textContent=english?'Visit details ↗':'Besuch ansehen ↗';
            main.appendChild(a);
          }
        }
      });
      // Date-only publications are still real public visits.
      // They remain in the directory rather than occupying a featured report card.
      var reportIds=new Set(reports.map(function(r){return r.id;}));
      if(Array.isArray(data.published)){
        data.published.forEach(function(item){
          if(!item||typeof item.id!=='string'||!/^[a-z0-9-]+$/.test(item.id)||reportIds.has(item.id))return;
          var entry=document.getElementById(item.id);
          if(!entry)return;
          var status=entry.querySelector('.restaurant-list-entry-status');
          if(status){
            status.textContent=english?'Visit online':'Besuch online';
            status.classList.add('is-published');
          }
          var main=entry.querySelector('.restaurant-list-entry-main');
          if(main&&!main.querySelector('a[href*="bericht.php"]')){
            var link=document.createElement('a');
            link.href=(english?'../':'')+'redaktion/bericht.php?id='+encodeURIComponent(item.id);
            link.className='restaurant-entry-report';
            link.textContent=english?'View visit ↗':'Besuch ansehen ↗';
            main.appendChild(link);
          }
        });
      }
      document.querySelectorAll('li.restaurant-list-entry').forEach(function(entry){
        var details=summary(entry.id);if(details.children.length)entry.append(details);
        if(data.ratings&&data.ratings[entry.id]){
          var status=entry.querySelector('.restaurant-list-entry-status');
          if(status){status.textContent=english?'Rated':'Bewertet';status.classList.add('is-published');}
        }
      });

    }).catch(function(){/* General restaurant directory remains fully accessible offline. */});
})();
