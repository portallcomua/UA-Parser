jQuery(function($){
'use strict';
var selectors={}, currentItems=[], frame=$('#uap50-preview-frame'), sourceUrl='', activeKind='';
var fieldKinds=['title','description','price','image','gallery','brand','sku','color','size','material','attribute','category'];
var fieldLabels={title:['Назва','Title'],description:['Опис','Description'],price:['Ціна','Price'],image:['Головне фото','Main image'],gallery:['Галерея','Gallery'],brand:['Бренд','Brand'],sku:['Артикул','SKU'],color:['Колір','Color'],size:['Розмір','Size'],material:['Матеріал','Material'],attribute:['Характеристика','Attribute'],category:['Категорія','Category']};
var toolbar='<div class="uap50-selector-toolbar"><div class="uap50-selector-chips">';
fieldKinds.forEach(function(k){toolbar+='<button type="button" class="button uap50-field-chip" data-field="'+k+'">'+tr(fieldLabels[k][0],fieldLabels[k][1])+'</button>';});
toolbar+='</div><label class="uap50-mode-label"><input type="checkbox" id="uap50-select-mode" checked> '+tr('Режим вибору елементів','Element selection mode')+'</label></div>';
$('#uap50-preview-frame').before(toolbar);
$('#uap50-visual-profile-name').remove();
$('#uap50-save-profile').before('<input id="uap50-profile-name" type="text" maxlength="80" placeholder="'+tr('Назва профілю','Profile name')+'" style="max-width:220px">');
$('#uap50-visual .uap50-row').first().after('<label class="uap50-sitemap-opt"><input type="checkbox" id="uap50-include-sitemap"> '+tr('Додати sitemap для повного обходу сайту','Include sitemap for a full-site crawl')+'</label>');
$('#uap50-selector-fields').before('<div class="uap50-selected-preview"><strong>'+tr('Вибрані поля','Selected fields')+'</strong></div>');
function log(s){var b=$('#uap50-log');b.text('['+new Date().toLocaleTimeString()+'] '+s+'\n'+b.text());}
function req(action,data){data=data||{};data.action=action;data.nonce=UAP50.nonce;return $.post(UAP50.ajax,data);}
function esc(v){return $('<div>').text(v==null?'':String(v)).html();}
function tr(uk,en){return UAP50.language==='uk'?uk:en;}

if(!UAP50.isPro){
 $('#uap50-visual').html('<h2>'+tr('Візуальний конструктор — PRO','Visual selector — PRO')+'</h2><p>'+tr('Профілі, вибір полів, категорії та розширена черга доступні після активації UA Parser PRO через UA Project Manager → Pay Box. Базовий збір окремих сторінок залишається доступним.','Profiles, visual field selection, category discovery and advanced crawl are available after activating UA Parser PRO via UA Project Manager → Pay Box. Basic single-page collection remains available.')+'</p>');
 $('#uap50-crawl,#uap50-resume-queue,#uap50-export-profile-btn').prop('disabled',true);
 return;
}
$('#uap50-source-filter').on('change',function(){
 var selected=$(this).val()||'all';
 $('#uap50-results .uap50-item').each(function(){
  var visible=selected==='all'||($(this).attr('data-content-type')||'page')===selected;
  $(this).toggle(visible);
  if(!visible)$(this).find('input[type="checkbox"]').prop('checked',false);
 });
 var any=$('#uap50-results .uap50-item:visible input[type="checkbox"]:checked').length>0;
 $('#uap50-publish,#uap50-export,#uap50-export-profile-btn').prop('disabled',!any);
});
function preview(){
 sourceUrl=$('#uap50-url').val().trim();if(!sourceUrl){log(tr('Спочатку введіть URL.','Enter a URL first.'));return;}
 $('#uap50-preview').prop('disabled',true).text(tr('Завантаження…','Loading…'));
 req('uap50_preview',{url:sourceUrl}).done(function(r){
  if(!r.success){log(r.data.message||tr('Помилка попереднього перегляду.','Preview failed.'));return;}
  frame.attr('srcdoc',r.data.html);$('#uap50-selector-fields').empty();selectors={};activeKind='';$('.uap50-field-chip').removeClass('button-primary');log(tr('Попередній перегляд готовий. Спочатку виберіть тип поля, потім торкніться елемента.','Preview ready. Choose a field type, then tap an element.'));
 }).fail(function(x){log(x.responseJSON&&x.responseJSON.data?x.responseJSON.data.message:tr('Помилка завантаження.','Loading failed.'));})
 .always(function(){$('#uap50-preview').prop('disabled',false).text(tr('Оновити попередній перегляд','Refresh preview'));});
}
$('#uap50-preview').on('click',preview);

$('#uap50-url').on('change blur',function(){var u=$(this).val().trim();if(!$('#uap50-domain').val()&&u){try{var p=new URL(u);$('#uap50-domain').val(p.origin);}catch(e){}}});
$('#uap50-discover-categories').on('click',function(){
 var url=$('#uap50-category-url').val().trim()||$('#uap50-domain').val().trim()||$('#uap50-url').val().trim();
 if(!url){log(tr('Вкажіть домен або сторінку для пошуку категорій.','Enter a domain or page to discover categories.'));return;}
 var button=$(this);button.prop('disabled',true).text(tr('Шукаю…','Discovering…'));
 req('uap50_discover_categories',{url:url}).done(function(r){
  if(!r.success){log(r.data.message||tr('Не вдалося знайти категорії.','Could not discover categories.'));return;}
  var list=r.data.categories||[],html='<div class="uap50-category-head"><b>'+tr('Знайдені категорії','Discovered categories')+' ('+list.length+')</b> <label><input type="checkbox" id="uap50-category-all" checked> '+tr('Вибрати всі','Select all')+'</label></div>';
  if(!list.length)html+='<p>'+tr('Категорії не визначено автоматично. Вкажіть конкретне посилання вручну.','No categories were detected automatically. Enter a category URL manually.')+'</p>';
  list.forEach(function(c,i){html+='<label class="uap50-category-choice"><input type="checkbox" class="uap50-category-check" value="'+esc(c.url)+'" checked> <span>'+esc(c.label||c.url)+'</span><small>'+esc(c.url)+'</small></label>';});
  $('#uap50-category-list').html(html).prop('hidden',false);
  log(tr('Знайдено категорій: ','Categories found: ')+list.length+'. '+tr('Зніміть позначки з непотрібних розділів.','Uncheck sections you do not need.'));
 }).fail(function(x){log(x.responseJSON&&x.responseJSON.data?x.responseJSON.data.message:tr('Помилка пошуку категорій.','Category discovery failed.'));})
 .always(function(){button.prop('disabled',false).text(tr('Знайти категорії','Discover categories'));});
});
$('#uap50-category-list').on('change','#uap50-category-all',function(){$('.uap50-category-check').prop('checked',this.checked);});
$('#uap50-category-list').on('change','.uap50-category-check',function(){var all=$('.uap50-category-check').length=== $('.uap50-category-check:checked').length;$('#uap50-category-all').prop('checked',all);});
$('.uap50-field-chip').on('click',function(){activeKind=$(this).data('field');$('.uap50-field-chip').removeClass('button-primary');$(this).addClass('button-primary');});
$('#uap50-select-mode').on('change',function(){if(frame[0]&&frame[0].contentWindow)frame[0].contentWindow.postMessage({uap50Mode:this.checked?'select':'scroll'},'*');});
window.addEventListener('message',function(ev){
 if(ev.source!==frame[0].contentWindow||!ev.data||!ev.data.uap50Selector)return;
 var d=ev.data.uap50Selector;
 var suggested=fieldKinds.includes(d.suggestedField)?d.suggestedField:'description';
 var kind=activeKind||suggested;activeKind='';$('.uap50-field-chip').removeClass('button-primary');
 var current=Array.isArray(selectors[kind])?selectors[kind]:(selectors[kind]?[selectors[kind]]:[]);
 if(current.indexOf(d.selector)!==-1){log(tr('Цей селектор уже додано.','This selector is already added.'));return;}
 req('uap50_selector_extract',{url:sourceUrl,selector:d.selector}).done(function(r){
  if(!r.success){log(r.data.message||tr('Не вдалося перевірити селектор.','Could not validate selector.'));return;}
  selectors[kind]=current.concat([d.selector]);
  var vals=r.data.values||[],label=fieldLabels[kind]||[kind,kind];
  var html='<div class="uap50-selector-row" data-kind="'+esc(kind)+'" data-selector="'+esc(d.selector)+'"><b>'+esc(tr(label[0],label[1]))+'</b><button type="button" class="button-link uap50-remove-selector">'+tr('Видалити','Remove')+'</button><small>'+tr('Знайдено значень: ','Values found: ')+r.data.count+'</small><div class="uap50-selector-values">';
  vals.slice(0,8).forEach(function(v){if((kind==='image'||kind==='gallery')&&(v.indexOf('http://')===0||v.indexOf('https://')===0)){html+='<img src="'+esc(v)+'" alt="" loading="lazy">';}else{html+='<span>'+esc(v)+'</span>';}});html+='</div><details class="uap50-selector-technical"><summary>'+tr('Технічний селектор','CSS selector')+'</summary><code>'+esc(d.selector)+'</code></details></div>';
  $('#uap50-selector-fields').append(html);
 }).fail(function(x){log(x.responseJSON&&x.responseJSON.data?x.responseJSON.data.message:tr('Помилка перевірки CSS-селектора.','CSS selector validation failed.'));});
});
$('#uap50-selector-fields').on('click','.uap50-remove-selector',function(){
 var row=$(this).closest('.uap50-selector-row'),kind=row.attr('data-kind'),selector=row.attr('data-selector');
 var current=Array.isArray(selectors[kind])?selectors[kind]:(selectors[kind]?[selectors[kind]]:[]);
 selectors[kind]=current.filter(function(value){return value!==selector;});if(!selectors[kind].length)delete selectors[kind];row.remove();
});
$('#uap50-save-profile').on('click',function(){
 var name=$('#uap50-profile-name').val().trim();if(!name){$('#uap50-profile-name').trigger('focus');log(tr('Вкажіть назву профілю.','Enter a profile name.'));return;}
 sourceUrl=$('#uap50-url').val().trim()||sourceUrl;
 req('uap50_profile_save',{name:name,data:{url:sourceUrl,selectors:selectors}}).done(function(r){if(r.success){log(tr('Профіль «'+name+'» збережено.','Profile “'+name+'” saved.'));loadProfiles();}else log(r.data.message||tr('Помилка збереження профілю.','Could not save profile.'));}).fail(function(x){log(x.responseJSON&&x.responseJSON.data?x.responseJSON.data.message:tr('Помилка збереження профілю.','Profile save failed.'));});
});
function loadProfiles(){req('uap50_profile_list').done(function(r){if(!r.success)return;var s=$('#uap50-profile-list').empty().append('<option value="">'+tr('Виберіть профіль','Select a profile')+'</option>');$.each(r.data.profiles||{},function(id,p){s.append($('<option>').val(id).text(p.name));});});}
$('#uap50-profile-list').on('change',function(){var id=$(this).val();if(!id)return;req('uap50_profile_list').done(function(r){var p=r.data.profiles[id];if(!p)return;selectors=p.data.selectors||{};if(p.data.url)$('#uap50-url').val(p.data.url);sourceUrl=p.data.url||sourceUrl;$('#uap50-selector-fields').empty();Object.keys(selectors).forEach(function(kind){var list=Array.isArray(selectors[kind])?selectors[kind]:[selectors[kind]];list.forEach(function(sel){$('#uap50-selector-fields').append('<div class="uap50-selector-row" data-kind="'+esc(kind)+'" data-selector="'+esc(sel)+'"><b>'+esc(kind)+'</b> <code>'+esc(sel)+'</code><button type="button" class="button-link uap50-remove-selector">'+tr('Видалити','Remove')+'</button></div>');});});});});
function runQueue(resume){
 var url=$('#uap50-url').val().trim();if(!url){log(tr('Вкажіть адресу для черги.','Enter a URL for the crawl queue.'));return;}
 if($('#uap50-category-list').is(':visible')&&$('.uap50-category-check').length&&!$('.uap50-category-check:checked').length){log(tr('Оберіть хоча б одну категорію або вкажіть конкретне посилання.','Select at least one category or enter a specific category URL.'));return;}
 $('#uap50-crawl').prop('disabled',true);$('#uap50-bar').css('width','1%');$('#uap50-percent').text('0%');$('#uap50-status').text(tr('Запуск черги…','Starting queue…'));
 if(resume){step();}else{var rootUrl=$('#uap50-domain').val().trim()||url;var selectedUrls=$('.uap50-category-check:checked').map(function(){return this.value;}).get();if(!selectedUrls.length&&$('#uap50-category-url').val().trim())selectedUrls=[$('#uap50-category-url').val().trim()];if(!selectedUrls.length)selectedUrls=[url];req('uap50_queue_start',{url:rootUrl,selected_urls:JSON.stringify(selectedUrls),selectors:JSON.stringify(selectors),include_sitemap:$('#uap50-include-sitemap').is(':checked')?'1':'0'}).done(function(r){if(!r.success){log(r.data.message||tr('Чергу не запущено.','Could not start the queue.'));$('#uap50-crawl').prop('disabled',false);return;}step();}).fail(function(x){log(x.responseJSON&&x.responseJSON.data?x.responseJSON.data.message:tr('Помилка запуску черги.','Queue start failed.'));$('#uap50-crawl').prop('disabled',false);});}
 function step(){
  req('uap50_queue_step',{batch:1}).done(function(r){
   if(!r.success){log(r.data.message||tr('Помилка черги.','Queue error.'));$('#uap50-crawl').prop('disabled',false);return;}
   var d=r.data, pct=d.done?100:Math.min(95,Math.round(d.scanned/(d.scanned+d.remaining+1)*100));
   currentItems=d.items||[];window.UAP50Collected=currentItems;$('#uap50-bar').css('width',pct+'%');$('#uap50-percent').text(pct+'%');$('#uap50-status').text(tr('Оброблено сторінок: ','Pages processed: ')+d.scanned+'; '+tr('у черзі: ','remaining: ')+d.remaining);
   if(d.done){
   var cards='<p>'+tr('Знайдено матеріалів: ','Items found: ')+(d.items||[]).length+'</p><div class="uap50-grid">';(d.items||[]).forEach(function(it){cards+='<article class="uap50-item" data-item-id="'+esc(it.id)+'" data-content-type="'+esc(it.content_type||'page')+'"><label><input type="checkbox" class="uap50-advanced-select" checked value="'+esc(it.id)+'"> <b>'+esc(it.title||tr('Без назви','Untitled'))+'</b></label><small>'+tr('Тип: ','Type: ')+esc(it.content_type||'page')+'</small><small>'+esc(it.source_url)+'</small>';if(it.images&&it.images.length){cards+='<div class="uap50-gallery">';it.images.forEach(function(im){cards+='<img src="'+esc(im)+'" alt="" loading="lazy">';});cards+='</div><small>'+tr('Фото в галереї: ','Gallery images: ')+it.images.length+'</small>';}if(it.attributes){cards+='<dl class="uap50-attributes">';Object.keys(it.attributes).forEach(function(k){var vals=Array.isArray(it.attributes[k])?it.attributes[k]:[it.attributes[k]];cards+='<dt>'+esc(k)+'</dt><dd>'+esc(vals.join(' / '))+'</dd>';});cards+='</dl>';}if(it.variations&&it.variations.length)cards+='<small>'+tr('Варіантів товару: ','Product variations: ')+it.variations.length+'</small>';cards+='<details class="uap50-editor"><summary>'+tr('Редагувати матеріал і галерею','Edit item and gallery')+'</summary><label>'+tr('Назва','Title')+'<input class="uap50-edit-title" value="'+esc(it.title||'')+'"></label><label>'+tr('Опис','Description')+'<textarea class="uap50-edit-description">'+esc(it.description||'')+'</textarea></label><label>'+tr('Короткий опис','Short description')+'<textarea class="uap50-edit-short-description">'+esc(it.short_description||'')+'</textarea></label><label>'+tr('Категорії — через кому','Categories — comma-separated')+'<input class="uap50-edit-categories" value="'+esc((it.categories||[]).join(', '))+'"></label><label>'+tr('Мітки — через кому','Tags — comma-separated')+'<input class="uap50-edit-tags" value="'+esc((it.tags||[]).join(', '))+'"></label><label>'+tr('Ціна','Price')+'<input class="uap50-edit-price" value="'+esc(it.price||'')+'"></label><label>'+tr('Валюта ціни','Price currency')+'<input class="uap50-edit-currency" value="'+esc(it.price_currency||'')+'"></label><label>'+tr('Фото галереї — одне URL на рядок (перше фото — головне)','Gallery images — one URL per line (first image is featured)')+'<textarea class="uap50-edit-images">'+esc((it.images||[]).join('\n'))+'</textarea></label><label>'+tr('Атрибути — JSON','Attributes — JSON')+'<textarea class="uap50-edit-attributes">'+esc(JSON.stringify(it.attributes||{},null,2))+'</textarea></label><label>'+tr('Варіації — JSON','Variations — JSON')+'<textarea class="uap50-edit-variations">'+esc(JSON.stringify(it.variations||[],null,2))+'</textarea></label><button type="button" class="button uap50-save-item">'+tr('Зберегти зміни','Save changes')+'</button></details><p>'+esc((it.description||'').replace(/<[^>]*>/g,'').slice(0,180))+'</p></article>';});cards+='</div>';$('#uap50-results').html(cards);
 $('#uap50-source-filter').trigger('change');$('#uap50-publish,#uap50-export,#uap50-export-profile-btn').prop('disabled',!(d.items||[]).length);
   } else { $('#uap50-results-count').text((d.items||[]).length); }
   if(d.done){$('#uap50-status').text(tr('Чергу завершено','Queue completed'));$('#uap50-crawl').prop('disabled',false);log(tr('Черга завершена. Сторінок: ','Queue completed. Pages: ')+d.scanned+'; нових матеріалів: '+d.added+'; помилок: '+d.errors+'.');(d.error_messages||[]).forEach(function(e){log(tr('Помилка: ','Error: ')+e);});}
   else window.setTimeout(step,150);
  }).fail(function(x){$('#uap50-crawl').prop('disabled',false);log(x.responseJSON&&x.responseJSON.data?x.responseJSON.data.message:tr('Помилка кроку черги.','Queue step failed.'));});
 }
}
$('#uap50-results').on('change','.uap50-advanced-select, .uap50-select',function(){var any=$('.uap50-advanced-select:checked, .uap50-select:checked').length>0;$('#uap50-publish,#uap50-export,#uap50-export-profile-btn').prop('disabled',!any);});
$('#uap50-results').on('click','.uap50-save-item',function(){
 var card=$(this).closest('.uap50-item'),id=String(card.data('item-id')||card.find('input[type=checkbox]').val()),items=window.UAP50Collected||currentItems;
 var item=items.find(function(x){return String(x.id)===id;});if(!item){log(tr('Не знайдено запис для збереження.','Record to save was not found.'));return;}
 try{
 item.title=card.find('.uap50-edit-title').val();
 item.description=card.find('.uap50-edit-description').val();
 item.short_description=card.find('.uap50-edit-short-description').val();
 item.categories=card.find('.uap50-edit-categories').val().split(',').map(function(x){return x.trim();}).filter(Boolean);
 item.tags=card.find('.uap50-edit-tags').val().split(',').map(function(x){return x.trim();}).filter(Boolean);
 item.price=card.find('.uap50-edit-price').val();
 item.price_currency=card.find('.uap50-edit-currency').val().trim().toUpperCase();
 item.images=card.find('.uap50-edit-images').val().split(/\r?\n/).map(function(x){return x.trim();}).filter(Boolean);
 item.attributes=JSON.parse(card.find('.uap50-edit-attributes').val()||'{}');
 item.variations=JSON.parse(card.find('.uap50-edit-variations').val()||'[]');
 }catch(e){log(tr('Перевірте JSON атрибутів і варіацій: ','Check the attributes and variations JSON: ')+e.message);return;}
 req('uap50_items_update',{items:JSON.stringify(items)}).done(function(r){if(r.success){window.UAP50Collected=r.data.items;currentItems=r.data.items;log(tr('Зміни збережено. Фото: ','Changes saved. Images: ')+item.images.length+', груп атрибутів: '+Object.keys(item.attributes).length);}else log(r.data.message||tr('Не вдалося зберегти зміни.','Could not save changes.'));}).fail(function(x){log(x.responseJSON&&x.responseJSON.data?x.responseJSON.data.message:'Помилка збереження.');});
});
$('#uap50-crawl').off('click').on('click',function(){runQueue(false);});
$('#uap50-resume-queue').on('click',function(){runQueue(true);});
req('uap50_queue_status').done(function(r){if(r.success&&r.data.active){$('#uap50-resume-queue').show();if(r.data.url)$('#uap50-url').val(r.data.url);$('#uap50-status').text('Збережена черга: сторінок оброблено '+r.data.scanned+', залишилось '+r.data.remaining);}});
var oldPublish=$('#uap50-publish').clone();$('#uap50-publish').off('click').on('click',function(){
 var selectedIds=$('.uap50-advanced-select:checked, .uap50-select:checked').map(function(){return this.value;}).get();
 if(!selectedIds.length){log(tr('Оберіть хоча б один матеріал.','Select at least one item.'));return;}
 if(!window.confirm(tr('Опублікувати '+selectedIds.length+' вибраних матеріалів?','Publish '+selectedIds.length+' selected items?')))return;
 var button=$(this);button.prop('disabled',true);progress(0,tr('Підготовка публікації…','Preparing publication…'));
 req('uap50_publish_start',{post_type:$('#uap50-type').val(),post_status:$('#uap50-post-status').val(),selected_json:JSON.stringify(selectedIds)}).done(function(startResponse){
  if(!startResponse.success){log(startResponse.data.message||tr('Не вдалося запустити публікацію.','Could not start publication.'));button.prop('disabled',false);return;}
  log(tr('Публікацію запущено: ','Publication started: ')+startResponse.data.total+' '+tr('матеріалів.','items.'));
  function step(){
   req('uap50_publish_step').done(function(response){
    if(!response.success){log(response.data.message||'Помилка кроку публікації.');button.prop('disabled',false);progress(0,tr('Публікацію перервано','Publication interrupted'));return;}
    var d=response.data;progress(d.percent,tr('Опубліковано ','Published ')+d.processed+tr(' із ',' of ')+d.total);
    if(d.last){
     if(d.last.status==='created'){log(tr('Створено #','Created #')+d.last.id+': '+d.last.title+'; '+tr('зображень: ','images: ')+(d.last.images||0)+'; '+tr('варіацій: ','variations: ')+(d.last.variations||0));(d.last.variation_errors||[]).forEach(function(e){log(tr('Помилка варіації: ','Variation error: ')+e);});}
     else if(d.last.status==='duplicate')log(tr('Дублікат пропущено: ','Duplicate skipped: ')+d.last.title);
     else log(tr('Помилка «'+(d.last.title||'матеріал')+'»: '+d.last.message,'Error for “'+(d.last.title||'item')+'”: '+d.last.message));
    }
    if(d.done){
     log(tr('Публікацію завершено. Створено: ','Publication completed. Created: ')+d.created.length+'; '+tr('дублікатів: ','duplicates: ')+d.duplicates+'; '+tr('помилок: ','errors: ')+d.errors.length+'.');
     (d.errors||[]).forEach(function(e){log(tr('Не вдалося опублікувати «'+e.title+'»: '+e.message,'Could not publish “'+e.title+'”: '+e.message));});
     button.prop('disabled',$('.uap50-advanced-select:checked, .uap50-select:checked').length===0);
     progress(100,tr('Публікацію завершено','Publication completed'));
    }else window.setTimeout(step,120);
   }).fail(function(x){log(x.responseJSON&&x.responseJSON.data?x.responseJSON.data.message:tr('Помилка зв’язку під час публікації.','Network error during publication.'));button.prop('disabled',false);progress(0,tr('Публікацію перервано','Publication interrupted'));});
  }
  step();
 }).fail(function(x){log(x.responseJSON&&x.responseJSON.data?x.responseJSON.data.message:'Не вдалося запустити публікацію.');button.prop('disabled',false);progress(0,tr('Помилка запуску','Start failed'));});
});
$('#uap50-delimiter-mode').on('change',function(){$('#uap50-delimiter').toggle($(this).val()==='custom').val($(this).val()==='custom'?'':$(this).val());});
$('#uap50-delimiter').hide();
$('#uap50-export-profile-btn').on('click',function(){
 var form=$('<form method="post"></form>').attr('action',UAP50.ajax);
 form.append($('<input type="hidden" name="action">').val('uap50_export_profile'));
 form.append($('<input type="hidden" name="nonce">').val(UAP50.nonce));
 form.append($('<input type="hidden" name="profile">').val($('#uap50-export-profile').val()));
 var mode=$('#uap50-delimiter-mode').val()||';';var delimiter=mode==='custom'?($('#uap50-delimiter').val()||';'):mode;
 form.append($('<input type="hidden" name="delimiter">').val(delimiter));
 form.append($('<input type="hidden" name="selected_json">').val(JSON.stringify($('.uap50-advanced-select:checked, .uap50-select:checked').map(function(){return this.value;}).get())));
 $('body').append(form);form.trigger('submit');form.remove();
});
loadProfiles();
});