/* global SpCal, jQuery */
/* SP Calendar PRO – calendar.js  v10.15.0 — sondage post-événement */

(function ($) {
    'use strict';

    // Recherche de personnes sans accents ni ordre (10/12/2026).
    function spN(s){return String(s||'').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g,'').replace(/[-'\u2019]/g,' ');}function spTrouve(t,q){var m=spN(q).split(/\s+/),x=spN(t);for(var i=0;i<m.length;i++){if(m[i]&&x.indexOf(m[i])===-1)return false;}return true;}

    var CAL = {
        year:   new Date().getFullYear(),
        month:  new Date().getMonth() + 1,
        events: [],
        catColors: {},
        todayStr: (function(){ var t=new Date(); return t.getFullYear()+'-'+String(t.getMonth()+1).padStart(2,'0')+'-'+String(t.getDate()).padStart(2,'0'); })(),

        currentDate:   '',
        editingEvent:  null,
        activeTab:     'details',
        presences:     {},
        notes:         {},      // {eleve_id: 'grade saisi'} — examens
        elevesAll:     [],
        elevesByGroup: {},
        catsSaisie:    [],      // categories saisie pour filtres presences/examen
        catsSaisieAge: [],      // tranches age (cache modale)
        elevesPourCiblage: null, // [{id, nom}] — cache lazy pour "Ajouter des élèves spécifiques"
        inscExtraIds:  [],      // IDs élèves ajoutés manuellement au ciblage de l'événement en cours

        // Disponibilités entraîneurs
        trainersList:  [],      // [{id, nom, nom_public}]
        disposByDate:  {},      // {'YYYY-MM-DD': {trainer_id: {disponible:1/0, note:''}}}
        disposLoaded:  false,   // flag : dispos chargées pour le mois courant

        // Couleurs calendrier — weekends & vacances Zone C
        weColor:  '#f3f4f6',
        vacColor: '#fef9c3',
        vacances: [],           // [{label, start, end}] — périodes vacances Zone C

        // Compétition
        compEpreuves:  [],      // [{id, nom, ordre, resultats:{eleve_id:{medaille,score}}}]
        compEleves:    [],      // [{id, nom, categorie_age, categorie_saisie}]
        compResultats: {},      // {epreuve_id: {eleve_id: {medaille,score}}} — édition en cours

        /* ═══════════════════════════════ INIT */
        init: function () {
            try { CAL.catColors = JSON.parse(SpCal.catColors || '{}'); } catch(e) {}
            try { CAL.vacances  = JSON.parse(SpCal.vacances  || '[]'); } catch(e) {}
            CAL.weColor  = SpCal.weColor  || '#f3f4f6';
            CAL.vacColor = SpCal.vacColor || '#fef9c3';
            var stored = sessionStorage.getItem('sp_cal_ym');
            if (stored) { var p = stored.split('-'); CAL.year = +p[0]; CAL.month = +p[1]; }
            CAL.updateTodayLabel();
            CAL.loadMonth();
            CAL.bindNav();
            if (SpCal.isAdmin === '1') {
                CAL.bindAdmin();
                // Afficher le badge si des annulations groupées sont en attente
                var pending = parseInt(SpCal.annulPending || window._spCalAnnulPending || 0);
                if (pending > 0) CAL.updatePendingBadge(pending);
            }
        },

        /* ═══════════════════════════════ NAVIGATION */
        bindNav: function () {
            $('#cal-prev').on('click', function(){ CAL.navigate(-1); });
            $('#cal-next').on('click', function(){ CAL.navigate(1);  });
            $('#cal-today-btn').on('click', function(){
                CAL.year = new Date().getFullYear(); CAL.month = new Date().getMonth()+1; CAL.loadMonth();
            });
        },
        navigate: function (d) {
            CAL.month += d;
            if (CAL.month > 12){ CAL.month=1; CAL.year++; }
            if (CAL.month < 1) { CAL.month=12; CAL.year--; }
            sessionStorage.setItem('sp_cal_ym', CAL.year+'-'+CAL.month);
            CAL.loadMonth();
        },
        updateTodayLabel: function () {
            $('#cal-today-label').text(new Date().toLocaleDateString('fr-FR',{weekday:'long',day:'numeric',month:'long'}));
        },

        /* ═══════════════════════════════ CHARGEMENT */
        loadMonth: function () {
            var M=['Janvier','Février','Mars','Avril','Mai','Juin','Juillet','Août','Septembre','Octobre','Novembre','Décembre'];
            $('#cal-title').text(M[CAL.month-1]+' '+CAL.year);
            $('#cal-loading').show(); $('#cal-grid-wrap').hide();
            CAL.disposLoaded = false;
            var evDone = false, dispoDone = false;
            function tryRender() {
                if (evDone && dispoDone) { $('#cal-loading').hide(); $('#cal-grid-wrap').show(); CAL.renderGrid(); }
            }
            $.post(SpCal.ajaxurl, {action:'sp_cal_get_events', nonce:SpCal.nonce, year:CAL.year, month:CAL.month}, function(res){
                if (res.success) { CAL.events = res.data; }
                evDone = true; tryRender();
            }).fail(function(){ evDone = true; tryRender(); });
            $.post(SpCal.ajaxurl, {action:'sp_cal_get_trainer_dispos', nonce:SpCal.nonce, year:CAL.year, month:CAL.month}, function(res){
                if (res.success) {
                    CAL.trainersList = res.data.trainers || [];
                    CAL.disposByDate = res.data.dispos   || {};
                    CAL.disposLoaded = true;
                }
                dispoDone = true; tryRender();
            }).fail(function(){ dispoDone = true; tryRender(); });
        },

        /* ═══════════════════════════════ GRILLE */
        renderGrid: function () {
            var DAYS = ['Lun','Mar','Mer','Jeu','Ven','Sam','Dim'];
            var today = new Date();
            var tStr  = today.getFullYear()+'-'+String(today.getMonth()+1).padStart(2,'0')+'-'+String(today.getDate()).padStart(2,'0');
            var firstDow = (new Date(CAL.year,CAL.month-1,1).getDay()+6)%7;
            var lastDay  = new Date(CAL.year,CAL.month,0).getDate();
            var total    = Math.ceil((firstDow+lastDay)/7)*7;

            var header = '<div class="sp-cal-header">'+DAYS.map(function(d){return '<div>'+d+'</div>';}).join('')+'</div>';
            var grid   = '<div class="sp-cal-grid">';
            for (var c=0; c<total; c++) {
                var day   = c-firstDow+1;
                var other = day<1||day>lastDay;
                var ds    = other ? '' : CAL.year+'-'+String(CAL.month).padStart(2,'0')+'-'+String(day).padStart(2,'0');
                var cls   = 'sp-cal-day'+(other?' other-month':'')+(ds===tStr?' today':'');
                // Fond week-end et vacances Zone C
                var cellBg = '';
                if ( !other && ds ) {
                    var dow = new Date(CAL.year, CAL.month-1, day).getDay(); // 0=dim, 6=sam
                    if ( CAL.isVacance(ds) )       { cellBg = CAL.vacColor; }
                    else if ( dow===0 || dow===6 )  { cellBg = CAL.weColor;  }
                }
                grid += '<div class="'+cls+'" data-date="'+ds+'"'+(cellBg?' style="background:'+cellBg+';"':'')+'>'; 

                if (!other) {
                    grid += '<div class="sp-day-num">'+day+'</div>';

                    // ── 1. Entraîneurs : empilés verticalement — uniquement les DISPONIBLES
                    if (CAL.trainersList.length > 0) {
                        var dayDispos = CAL.disposByDate[ds] || {};
                        var trainerHtml = '';
                        CAL.trainersList.forEach(function(t){
                            var d = dayDispos[t.id];
                            // N'afficher que les disponibles (disponible===1) ; masquer indispo et NR
                            if (!d || d.disponible !== 1) return;
                            var nom = (t.nom_public || t.nom);
                            var displayName = nom.length > 12 ? nom.substring(0,11)+'…' : nom;
                            var title = nom + (d.allers_retours === 2 ? ' — 2 allers-retours' : '') + (d.note ? ' — ' + d.note : '');
                            trainerHtml += '<div class="sp-trainer-row sp-trainer-ok" title="'+CAL.esc(title)+'">'
                                +'<span class="sp-trainer-icon">👤</span>'
                                +'<span class="sp-trainer-name">'+CAL.esc(displayName)+(d.allers_retours === 2 ? ' <b title="2 allers-retours">×2</b>' : '')+'</span>'
                                +(d.note?'<span class="sp-trainer-note-dot" title="'+CAL.esc(d.note)+'">●</span>':'')
                                +'</div>';
                        });
                        if (trainerHtml) grid += '<div class="sp-dispo-block">'+trainerHtml+'</div>';
                    }

                    // ── 2. Événements (cours, events, examens, annulations) ──
                    var eventsHtml = '';
                    var bdayHtml   = '';
                    var shown_annul = {};
                    CAL.events.forEach(function(ev){
                        if (ev.date !== ds) return;
                        var color, prefix, cls2;
                        if      (ev.type==='cours_recurrent') { color=CAL.resolveColor(ev.categorie,'#3B82F6'); prefix=CAL.resolveIcon(ev.categorie,'🔄 '); cls2='sp-evt-pill sp-pill-recurrent'; }
                        else if (ev.type==='annulation')      { if(shown_annul[ev.slot_id])return; shown_annul[ev.slot_id]=true; color='#ef4444'; prefix='🚫 '; cls2='sp-evt-pill sp-pill-annulation'; }
                        else if (ev.type==='cours')           { color=CAL.resolveColor(ev.categorie,'#7c3aed'); prefix=CAL.resolveIcon(ev.categorie,'⚡ '); cls2='sp-evt-pill sp-pill-ponctuel'; }
                        else if (CAL.estStageDan(ev))         { color=CAL.VIOLET_DAN; prefix='🥋 '; cls2='sp-evt-pill'; }   // stage prépa Dan qui compte, quel que soit son type (28/11/2026)
                        else if (ev.type==='examen')          { color='#b45309'; prefix='🎓 '; cls2='sp-evt-pill sp-evt-pill-examen'; }
                        else if (ev.type==='competition')     { color='#b8860b'; prefix='🏆 '; cls2='sp-evt-pill sp-pill-competition'; }
                        else if (ev.type==='anniversaire')    {
                            // Anniversaires → séparés, traités en bas
                            bdayHtml += '<span class="sp-pill-bday" data-id="'+CAL.esc(String(ev.id))+'">🎂 '+CAL.esc(ev.titre)+'</span>';
                            return;
                        }
                        else                                  { color=ev.couleur||'#3B82F6'; prefix='📅 '; cls2='sp-evt-pill'; }
                        var time  = ev.heure_debut ? ev.heure_debut+' ' : '';
                        var label = ev.type==='annulation' ? prefix+CAL.esc(ev.titre) : prefix+time+CAL.esc(ev.titre);
                        if (CAL.estStageDan(ev)) label += ' · <strong>'+CAL.niveauStageDan(ev)+'</strong>';
                        else if (CAL.niveauLigue(ev)) label += ' · <strong>'+CAL.niveauLigue(ev)+'</strong>';
                        eventsHtml += '<span class="'+cls2+'" style="background:'+color+';" data-id="'+CAL.esc(String(ev.id))+'">'+label+'</span>';
                    });
                    grid += eventsHtml;

                    // ── 3. Anniversaires — poussés en bas via wrapper flex ──
                    if (bdayHtml) grid += '<div class="sp-bday-block">'+bdayHtml+'</div>';
                }
                grid += '</div>';
            }
            grid += '</div>';
            $('#cal-grid-wrap').html(header+grid);
        },

        // Catégorie d'affichage d'un cours = son cours spécial, sinon sa ou ses disciplines
        // (« Taekwondo,Renforcement musculaire » : on prend la première qui a une couleur).
        styleCat: function (cat) {
            if (!cat) return null;
            var cles = [cat].concat(String(cat).split(',').map(function(s){ return s.trim(); }));
            for (var i = 0; i < cles.length; i++) {
                if (cles[i] && CAL.catColors[cles[i]] && CAL.catColors[cles[i]].color) return CAL.catColors[cles[i]];
            }
            return null;
        },

        resolveColor: function (cat, fallback) {
            var s = CAL.styleCat(cat);
            return s ? s.color : (fallback || '#3B82F6');
        },

        resolveIcon: function (cat, defaultIcon) {
            var s = CAL.styleCat(cat);
            return (s && s.icon) ? s.icon + ' ' : (defaultIcon || '');
        },

        isVacance: function (ds) {
            if (!ds || !CAL.vacances || !CAL.vacances.length) return false;
            for (var i=0; i<CAL.vacances.length; i++) {
                if (ds >= CAL.vacances[i].start && ds <= CAL.vacances[i].end) return true;
            }
            return false;
        },

        /* ═══════════════════════════════ ADMIN BINDINGS */
        bindAdmin: function () {
            $(document).on('click', '.sp-cal-day:not(.other-month)', function(e){
                if ($(e.target).closest('.sp-evt-pill').length) return;
                var date=$(this).data('date'); if(date) CAL.openModalDay(date);
            });
            $(document).on('click', '.sp-evt-pill', function(e){
                e.stopPropagation();
                CAL.openModalDay($(this).closest('.sp-cal-day').data('date'));
            });
            $('#sp-modal-close').on('click', CAL.closeModal);
            $('#sp-event-modal').on('click', function(e){ if($(e.target).is('#sp-event-modal')) CAL.closeModal(); });
            $('#btn-new-event').on('click', function(){ CAL.openModalForm(CAL.currentDate, null); });
            $('#btn-annul-lot').on('click', function(){ CAL.openLotModal(); });
            // Lien « Annuler des cours… » d'une période de vacances (Paramètres > Calendrier & vacances) :
            // la fenêtre s'ouvre directement sur cette période. Rien n'est annulé sans validation.
            var lotUrl = new URLSearchParams(window.location.search), reDate = /^\d{4}-\d{2}-\d{2}$/;
            if ($('#btn-annul-lot').length && reDate.test(lotUrl.get('lot_debut') || '') && reDate.test(lotUrl.get('lot_fin') || '')) {
                CAL.openLotModal();
                $('#sp-lot-debut').val(lotUrl.get('lot_debut'));
                $('#sp-lot-fin').val(lotUrl.get('lot_fin'));
                CAL.loadLot();
            }
            $('#btn-quick-presence').on('click', function(){
                var dayEvs = CAL.events.filter(function(ev){
                    return ev.date === CAL.currentDate && (ev.type==='cours_recurrent' || ev.type==='cours');
                });
                if (dayEvs.length === 0) {
                    // Aucun cours : message inline sans alert()
                    $('#pick-list').html('<p style="color:#b45309;font-size:13px;padding:10px 0;">⚠️ Aucun cours ce jour. Ajoutez d\'abord un cours ou créez un créneau récurrent.</p>');
                    CAL.showView('pick');
                    $('#sp-event-modal').addClass('open');
                } else if (dayEvs.length === 1) {
                    CAL.openPresencesForEvent(dayEvs[0]);
                } else {
                    // Plusieurs cours : afficher le sélecteur intégré dans la modale
                    CAL.showPickView(dayEvs);
                }
            });
            $('#btn-pick-back').on('click', function(){ CAL.showView('day'); });
            $('#btn-back-day').on('click',  function(){ CAL.showView('day'); });
            $(document).on('click','.sp-tab-btn:not(:disabled)', function(){ CAL.switchTab($(this).data('tab')); });
            // Présences
            $('#pres-all').on('click',         function(){ $('#pres-list input[type="checkbox"]').prop('checked',true).trigger('change'); });
            $('#pres-none').on('click',        function(){ $('#pres-list input[type="checkbox"]').prop('checked',false).trigger('change'); });
            $('#pres-search').on('input',      function(){ CAL.applyPresFilter(); });
            $('#pres-flt-saisie').on('change', function(){ CAL.applyPresFilter(); });
            // Examen
            $('#exam-search').on('input',      function(){ CAL.applyExamFilter(); });
            $('#exam-flt-saisie').on('change', function(){ CAL.applyExamFilter(); });
            $('#exam-select-all').on('click',  function(){
                $('#exam-list .sp-exam-row:visible .sp-exam-chk').prop('checked',true).trigger('change');
            });
            $('#btn-apply-grades').on('click', CAL.applyGrades);
            $('#btn-save-event').on('click',   CAL.saveEvent);
			$('#ev-type').on('change', function(){
			$('#ev-niveau-wrap').toggle($(this).val() === 'competition');
			$('#ev-prepa-dan-wrap').toggle($(this).val() !== 'cours');
			CAL.indicePrepaDan();
			});
			// Stage de préparation Dan (27/11/2026) : même règle de titre que class-eligibilite-dan.php.
			// Stages qui comptent pour le 1er Dan (départementaux / régionaux) : violet et 🥋 (28/11/2026).
			CAL.VIOLET_DAN = '#7E22CE';
			// Compétition venue de l'agenda de la Ligue : « Région · LIG » (28/11/2026).
			CAL.niveauLigue = function(ev){ if (ev && ev.type === 'examen' && ev.izd_examen) return ev.izd_examen; return (ev && ev.type === 'competition' && ev.ligue) ? (ev.niveau === 'departemental' ? 'Département' : 'Région') + ' · LIG' : ''; };   // examen Dan IzziDan : « Région · IZD » (28/11/2026)
			CAL.niveauStageDan = function(ev){ return !CAL.estStageDan(ev) ? '' : (ev.prepa_dan === 'regional' ? 'Région' : 'Département') + (ev.izzidan ? ' · IZD' : ''); };
			CAL.estStageDan = function(ev){ return !!ev && ev.type !== 'cours' && ev.type !== 'cours_recurrent' && (ev.prepa_dan === 'departemental' || ev.prepa_dan === 'regional'); };
			CAL.indicePrepaDan = function(){
				var t = ($('#ev-titre').val() || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
				var ressemble = /prepa(ration)?\b.*\bdan\b/.test(t) && !/\b[5-9]\s*(e|eme|ieme)?\s*dan\s+et\s+plus/.test(t);
				$('#ev-prepa-dan-indice').toggle(ressemble && $('#ev-prepa-dan').val() === '');
			};
			$('#ev-titre, #ev-prepa-dan').on('input change', function(){ CAL.indicePrepaDan(); });
            $('#btn-delete-event').on('click', CAL.deleteEvent);
            // Compétition
            $(document).on('click', '#btn-add-epreuve', function(){
                if (CAL.compEpreuves.length >= 6) { alert('Maximum 6 épreuves.'); return; }
                CAL.compEpreuves.push({ id: 0, nom: '', modalite: '', ordre: CAL.compEpreuves.length + 1 });
                CAL.renderCompEpreuves();
            });
            $(document).on('click', '#btn-save-epreuves',  CAL.saveCompEpreuves);
            $(document).on('click', '#btn-save-resultats', CAL.saveCompResultats);
            $(document).on('change', '#comp-flt-saisie',   function(){ CAL.renderCompResultats(); });
            // Sondage
            $(document).on('click', '#btn-sondage-add-note', function(){
                var idx = $('#sondage-questions-list .sp-sondage-q-row').length;
                $('#sondage-questions-list').append(CAL.sondageQuestionRow(idx, 'note', '', false));
            });
            $(document).on('click', '#btn-sondage-add-texte', function(){
                var idx = $('#sondage-questions-list .sp-sondage-q-row').length;
                $('#sondage-questions-list').append(CAL.sondageQuestionRow(idx, 'texte', '', false));
            });
            $(document).on('click', '.sp-sondage-q-del', function(){
                $(this).closest('.sp-sondage-q-row').remove();
            });
            $(document).on('click', '#btn-sondage-save', function(){
                var sondageId = $(this).data('sondage-id');
                var questions = [];
                $('#sondage-questions-list .sp-sondage-q-row').each(function(){
                    questions.push({
                        type:        $(this).find('.sp-q-type').val(),
                        question:    $(this).find('.sp-q-libelle').val(),
                        obligatoire: $(this).find('.sp-q-obligatoire').is(':checked') ? 1 : 0,
                    });
                });
                var $msg = $('#sondage-save-msg').hide();
                $.post(SpCal.ajaxurl, {
                    action:     'sp_save_sondage_questions',
                    nonce:      SpCal.nonce,
                    sondage_id: sondageId,
                    questions:  JSON.stringify(questions),
                }, function(resp) {
                    $msg.show()
                        .css('color', resp.success ? '#15803d' : '#c00')
                        .text(resp.success ? '✅ Enregistré' : '❌ ' + (resp.data || 'Erreur'));
                });
            });

            // Sondage — envoyer par email (manuel)
            $(document).on('click', '#btn-sondage-envoyer', function(){
                var eventId = CAL.editingEvent ? CAL.editingEvent.id : 0;
                var eleveIds = [];
                $('#sondage-eleves-list .sp-sondage-eleve-chk:checked').each(function(){
                    eleveIds.push($(this).val());
                });
                if (!eleveIds.length) {
                    alert('Cochez au moins un élève.');
                    return;
                }
                if (!confirm('Envoyer le sondage à ' + eleveIds.length + ' élève(s) ? Cette action est irréversible.')) return;
                var $msg = $('#sondage-envoyer-msg').hide();
                var $btn = $(this).prop('disabled', true).css('opacity', '0.6');
                $.post(SpCal.ajaxurl, {
                    action:    'sp_envoyer_sondage',
                    nonce:     SpCal.nonce,
                    event_id:  eventId,
                    eleve_ids: JSON.stringify(eleveIds),
                }, function(resp) {
                    $btn.prop('disabled', false).css('opacity', '1');
                    $msg.show();
                    if (resp.success) {
                        $msg.css('color', '#15803d').text('✅ ' + resp.data.sent + ' email(s) envoyé(s)' + (resp.data.en_file > 0 ? ' — envoi étalé : ' + resp.data.en_file + ' partiront dans les prochaines minutes.' : ''));
                        setTimeout(function(){ CAL.loadSondage(); }, 1500);
                    } else {
                        $msg.css('color', '#c00').text('❌ ' + (resp.data || 'Erreur'));
                    }
                });
            });
            // Upload document : handler change sur l'input file
            $(document).on('change', '#ev-document', function(){
                var file = this.files[0];
                if (!file) return;
                var evId = CAL.editingEvent ? CAL.editingEvent.id : 0;
                if (!evId) { alert('Enregistrez d\'abord l\'événement avant d\'ajouter un document.'); $(this).val(''); return; }
                CAL.uploadDocument(evId, file);
            });
            $(document).on('click', '#btn-delete-doc', function(){
                if (!CAL.editingEvent || !confirm('Supprimer le document joint ?')) return;
                CAL.deleteDocument(CAL.editingEvent.id);
            });
            // Dispos : délégation sur les spans role=button (évite styles WP admin sur <button>)
            $(document).on('click', '.sp-dispo-act:not(.sp-dispo-act-note):not(.sp-dispo-act-ar)', function(){
                var tid  = parseInt($(this).data('trainer-id'), 10);
                var date = $(this).data('date');
                var val  = $(this).data('val');
                CAL.saveDispo(tid, date, val, '');
            });
            $(document).on('click', '.sp-dispo-act-note', function(){
                var tid  = parseInt($(this).data('trainer-id'), 10);
                var date = $(this).data('date');
                var cur  = $(this).data('note') || '';
                var name = $(this).data('name') || '';
                var note = prompt('Note pour ' + name + ' :', cur);
                if (note === null) return;
                var cur_dispo = CAL.getDispoVal(tid, date);
                CAL.saveDispo(tid, date, cur_dispo !== null ? cur_dispo : 1, note);
            });
            $(document).on('click', '.sp-dispo-act-ar', function(){
                var tid   = parseInt($(this).data('trainer-id'), 10);
                var date  = $(this).data('date');
                var entry = (CAL.disposByDate[date] || {})[tid] || {};
                CAL.saveDispo(tid, date, 1, entry.note || '', parseInt($(this).data('ar'), 10));
            });
        },

        /* ═══════════════════════════════ VUE JOUR */
        openModalDay: function (date) {
            CAL.currentDate = date;
            var d     = new Date(date+'T00:00:00');
            var label = d.toLocaleDateString('fr-FR',{weekday:'long',day:'numeric',month:'long',year:'numeric'});
            $('#sp-modal-title').text(label.charAt(0).toUpperCase()+label.slice(1));

            var dayEv    = CAL.events.filter(function(ev){ return ev.date===date; });
            var recArr   = dayEv.filter(function(ev){ return ev.type==='cours_recurrent'; });
            var annArr   = dayEv.filter(function(ev){ return ev.type==='annulation'; });
            var ponctArr = dayEv.filter(function(ev){ return ev.type==='cours'||ev.type==='evenement'||ev.type==='examen'||ev.type==='competition'; });
            var bdayArr  = dayEv.filter(function(ev){ return ev.type==='anniversaire'; });

            // Récurrents + annulations
            var recHtml = '';
            recArr.forEach(function(ev){
                var time  = ev.heure_debut?(ev.heure_debut+(ev.heure_fin?' – '+ev.heure_fin:''))+' ':' ';
                var color = CAL.resolveColor(ev.categorie,'#3B82F6');
                recHtml += '<div class="sp-day-occ-item">'
                    +'<div class="sp-day-event-dot" style="background:'+color+';"></div>'
                    +'<div class="sp-day-event-info"><div class="sp-day-event-title">'+CAL.esc(ev.titre)+'</div>'
                    +'<div class="sp-day-event-time">🔄 '+time+'</div></div>'
                    +'<span class="sp-occ-btn sp-occ-btn-cancel" role="button" tabindex="0"'
                    +' data-slot-id="'+ev.slot_id+'" data-date="'+date+'"'
                    +' data-titre="'+CAL.esc(ev.titre)+'"'
                    +' data-heure-debut="'+(ev.heure_debut||'')+'"'
                    +' data-heure-fin="'+(ev.heure_fin||'')+'"'
                    +' data-categorie="'+CAL.esc(ev.categorie||'')+'"'
                    +'>🚫 Annuler</span>'
                    +'</div>';
            });
            annArr.forEach(function(ev){
                recHtml += '<div class="sp-day-occ-item sp-occ-annule">'
                    +'<div class="sp-day-event-dot" style="background:#ef4444;"></div>'
                    +'<div class="sp-day-event-info"><div class="sp-day-event-title" style="text-decoration:line-through;opacity:.6;">'+CAL.esc(ev.titre)+'</div>'
                    +'<div class="sp-day-event-time" style="color:#ef4444;">🚫 Cours annulé</div></div>'
                    +'<span class="sp-occ-btn sp-occ-btn-restore" role="button" tabindex="0" data-annul-id="'+ev.annul_id+'">✅ Rétablir</span>'
                    +'</div>';
            });
            if (recHtml) { $('#list-recurrents').html(recHtml); $('#section-recurrents').show(); }
            else         { $('#section-recurrents').hide(); }

            // Ponctuels + examens
            var ponctHtml = '';
            ponctArr.forEach(function(ev){
                var color = ev.type==='cours' ? CAL.resolveColor(ev.categorie,'#7c3aed') : CAL.estStageDan(ev) ? CAL.VIOLET_DAN : ev.type==='examen' ? '#b45309' : ev.type==='competition' ? '#b8860b' : (ev.couleur||'#3B82F6');
                var icon  = ev.type==='cours' ? '⚡' : CAL.estStageDan(ev) ? '🥋' : ev.type==='examen' ? '🎓' : '📅';
                var time  = ev.heure_debut?(ev.heure_debut+(ev.heure_fin?' – '+ev.heure_fin:'')):'' ;
                ponctHtml += '<div class="sp-day-event-item" data-id="'+ev.id+'">'
                    +'<div class="sp-day-event-dot" style="background:'+color+';"></div>'
                    +'<div class="sp-day-event-info"><div class="sp-day-event-title">'+icon+' '+CAL.esc(ev.titre)+(CAL.estStageDan(ev) ? ' <span style="color:'+CAL.VIOLET_DAN+';font-weight:700;">· '+CAL.niveauStageDan(ev)+'</span>' : (CAL.niveauLigue(ev) ? ' <span style="font-weight:700;">· '+CAL.niveauLigue(ev)+'</span>' : ''))+'</div>'
                    +(time?'<div class="sp-day-event-time">'+time+'</div>':'')+'</div>'
                    +'<button class="button button-small sp-btn-edit-event" data-id="'+ev.id+'">✏️</button>'
                    +'</div>';
            });
            if (ponctHtml) { $('#list-ponctuels').html(ponctHtml); $('#section-ponctuels').show(); }
            else           { $('#section-ponctuels').hide(); }

            // Anniversaires
            var bdayHtml = '';
            bdayArr.forEach(function(ev){ bdayHtml += '<div class="sp-bday-item">🎂 '+CAL.esc(ev.titre)+'</div>'; });
            if (bdayHtml) { $('#list-bdays').html(bdayHtml); $('#section-bdays').show(); }
            else          { $('#section-bdays').hide(); }

            $('#no-day-content').toggle(!recArr.length&&!annArr.length&&!ponctArr.length&&!bdayArr.length);

            // Disponibilités entraîneurs
            CAL.renderDispos(date);

            $('#list-recurrents').off('click')
                .on('click','.sp-occ-btn-cancel', function(){
                    var $btn = $(this);
                    CAL.openAnnulModal(
                        $btn.data('slot-id'),
                        $btn.data('date'),
                        $btn.data('titre'),
                        $btn.data('heure-debut'),
                        $btn.data('heure-fin'),
                        $btn.data('categorie')
                    );
                })
                .on('click','.sp-occ-btn-restore', function(){
                    if(confirm('Rétablir ce cours ?')) CAL.restoreSlot($(this).data('annul-id'));
                });
            $('#list-ponctuels').off('click')
                .on('click','.sp-btn-edit-event', function(){
                    var id=$(this).data('id'), ev=CAL.events.find(function(x){return x.id==id;});
                    if(ev) CAL.openModalForm(date,ev);
                })
                .on('click','.sp-day-event-item', function(e){
                    if($(e.target).closest('button').length) return;
                    var id=$(this).data('id'), ev=CAL.events.find(function(x){return x.id==id;});
                    if(ev) CAL.openModalForm(date,ev);
                });

            CAL.showView('day');
            $('#sp-event-modal').addClass('open');
        },

        /* ═══════════════════════════════ ANNULER / RÉTABLIR */

        /* Injecte la mini-modale d'annulation une seule fois dans le DOM */
        initAnnulModal: function() {
            if ($('#sp-annul-modal').length) return;
            $('body').append(
                '<div id="sp-annul-modal" style="display:none;position:fixed;inset:0;z-index:99999;background:rgba(0,0,0,.55);align-items:center;justify-content:center;">'
                +'<div style="background:#fff;border-radius:14px;padding:28px 32px;width:460px;max-width:92vw;box-shadow:0 8px 40px rgba(0,0,0,.22);">'
                +'<h3 id="sp-annul-modal-title" style="margin:0 0 6px;font-size:17px;color:#111;">🚫 Annuler un cours</h3>'
                +'<p id="sp-annul-modal-info" style="margin:0 0 18px;font-size:13px;color:#6b7280;"></p>'
                +'<label style="display:block;font-size:13px;font-weight:600;color:#374151;margin-bottom:6px;">Motif de l\'annulation</label>'
                +'<textarea id="sp-annul-motif" rows="4" style="width:100%;box-sizing:border-box;border:1px solid #e2e8f0;border-radius:8px;padding:10px 12px;font-size:13px;color:#111;resize:vertical;line-height:1.5;"></textarea>'
                +'<label style="display:flex;align-items:center;gap:8px;margin-top:14px;font-size:13px;cursor:pointer;">'
                +'<input type="checkbox" id="sp-annul-notifier" checked> <span>📧 Notifier les élèves par email</span></label>'
                +'<div id="sp-annul-grouper-wrap" style="margin-top:10px;padding:10px 14px;background:#f8fafc;border-radius:8px;border:1px solid #e2e8f0;">'
                +'<label style="display:flex;align-items:center;gap:8px;font-size:13px;cursor:pointer;">'
                +'<input type="checkbox" id="sp-annul-grouper"> <span>📦 Grouper avec d\'autres annulations <small style="color:#94a3b8;">(envoyer un récap unique plus tard)</small></span></label>'
                +'</div>'
                +'<div style="display:flex;justify-content:flex-end;gap:10px;margin-top:22px;">'
                +'<button id="sp-annul-cancel-btn" style="background:#f1f5f9;border:none;border-radius:8px;padding:9px 20px;font-size:13px;cursor:pointer;color:#374151;">Annuler</button>'
                +'<button id="sp-annul-confirm-btn" style="background:#ef4444;color:#fff;border:none;border-radius:8px;padding:9px 20px;font-size:13px;font-weight:600;cursor:pointer;">🚫 Confirmer l\'annulation</button>'
                +'</div>'
                +'</div></div>'
            );
            // Afficher/masquer "Grouper" selon la checkbox Notifier
            $(document).on('change','#sp-annul-notifier', function(){
                $('#sp-annul-grouper-wrap').toggle(this.checked);
                if (!this.checked) $('#sp-annul-grouper').prop('checked', false);
            });
            $(document).on('click','#sp-annul-cancel-btn', function(){ CAL.closeAnnulModal(); });
            $(document).on('click','#sp-annul-modal', function(e){
                if ($(e.target).is('#sp-annul-modal')) CAL.closeAnnulModal();
            });
        },

        openAnnulModal: function(slotId, date, titre, heureDebut, heureFin, categorie) {
            CAL.initAnnulModal();
            // Infos du cours
            var dateFmt = date ? date.split('-').reverse().join('/') : date;
            var horaire = heureDebut ? heureDebut.substring(0,5) + (heureFin ? ' – '+heureFin.substring(0,5) : '') : '';
            $('#sp-annul-modal-title').text('🚫 Annuler — ' + titre);
            $('#sp-annul-modal-info').text('📅 ' + dateFmt + (horaire ? '  ·  🕐 ' + horaire : ''));
            // Texte générique pré-rempli
            var motifDefault = 'Le cours ' + titre + ' du ' + dateFmt
                + (horaire ? ' (' + horaire + ')' : '')
                + ' est annulé. Nous nous en excusons et vous retrouverons au prochain cours.';
            $('#sp-annul-motif').val(motifDefault);
            $('#sp-annul-notifier').prop('checked', true);
            $('#sp-annul-grouper').prop('checked', false);
            $('#sp-annul-grouper-wrap').show();
            // Stocker les données dans la modale
            $('#sp-annul-modal').data({
                slotId: slotId, date: date, titre: titre,
                heureDebut: heureDebut, heureFin: heureFin, categorie: categorie
            }).css('display','flex');
            // Bind confirm
            $('#sp-annul-confirm-btn').off('click').on('click', function(){
                var d   = $('#sp-annul-modal').data();
                var motif   = $('#sp-annul-motif').val();
                var notifier = $('#sp-annul-notifier').is(':checked') ? 1 : 0;
                var grouper  = (notifier && $('#sp-annul-grouper').is(':checked')) ? 1 : 0;
                CAL.closeAnnulModal();
                CAL.cancelSlot(d.slotId, d.date, motif, notifier, grouper, d.categorie);
            });
            setTimeout(function(){ $('#sp-annul-motif').focus(); }, 80);
        },

        closeAnnulModal: function() {
            $('#sp-annul-modal').css('display','none');
        },

        cancelSlot: function (slotId, date, motif, notifier, grouper, categorie) {
            motif    = motif    || '';
            notifier = notifier || 0;
            grouper  = grouper  || 0;
            $.post(SpCal.ajaxurl, {
                action:      'sp_cal_save_event',
                nonce:       SpCal.nonce,
                event_id:    0,
                date:        date,
                slot_id:     slotId,
                type:        'annulation',
                titre:       'Annulation',
                description: motif,
                annul_notifier: notifier,
                annul_grouper:  grouper,
            }, function(res){
                if (res.success) {
                    CAL.closeModal();
                    CAL.loadMonth();
                    // Badge pending si groupé
                    if (grouper && notifier && res.data && res.data.pending_count > 0) {
                        CAL.updatePendingBadge(res.data.pending_count);
                    }
                    // Envoi immédiat : dire combien d'adhérents ont été prévenus (avant, rien
                    // ne s'affichait et un envoi à 0 destinataire passait inaperçu).
                    if (notifier && !grouper && res.data && typeof res.data.sent !== 'undefined') {
                        alert(res.data.sent > 0
                            ? '📧 Cours annulé : ' + res.data.sent + ' adhérent(s) prévenu(s) par email.' + (res.data.en_file > 0 ? '\n⏳ Envoi étalé : ' + res.data.en_file + ' email(s) partiront dans les prochaines minutes (page 📨 Envois).' : '')
                            : '⚠️ Cours annulé, mais aucun adhérent n\'a été trouvé pour la catégorie de ce créneau (« ' + (categorie || '—') + ' ») : aucun email envoyé.\n\nVérifiez les cases Discipline et Pour qui du créneau (page Créneaux).');
                    }
                } else {
                    alert('Erreur : ' + res.data);
                }
            });
        },
        restoreSlot: function (annulId) {
            $.post(SpCal.ajaxurl,{action:'sp_cal_delete_event',nonce:SpCal.nonce,event_id:annulId},function(res){
                if(res.success){CAL.closeModal();CAL.loadMonth();} else alert('Erreur.');
            });
        },

        /* ═══════════════════════════════ ANNULATION PAR LOT (05/10/2026)
           Vacances scolaires : le club maintient environ la moitié des cours (1 semaine sur 2
           ou 1 cours sur 2). On choisit une période, on coche les cours à annuler, un seul
           motif, un seul mail par adhérent (cours annulés + cours maintenus). */
        lotCours: [],
        LOT_MOTIF_VACANCES: 'Pendant les vacances scolaires, une partie des cours est maintenue. Voici le détail de vos cours sur la période.',
        LOT_MOTIF_FERIES: 'Le club ne donne pas cours les jours fériés. Voici vos cours annulés pour toute la saison.',
        /** Raccourci « Jours fériés de la saison » choisi (19/10/2026) : le serveur prend les jours fériés d'aujourd'hui à la fin de saison. */
        lotFeries: function () { return $('#sp-lot-vac').val() === 'feries'; },

        initLotModal: function () {
            if ($('#sp-lot-modal').length) return;
            var opts = '<option value="">— Choisir des dates —</option>'
                + '<option value="feries">🇫🇷 Jours fériés de la saison</option>';
            (CAL.vacances || []).forEach(function (v, i) {
                if (v.end < CAL.todayStr) return; // périodes passées inutiles
                opts += '<option value="' + i + '">' + CAL.esc((v.label || 'Vacances') + ' (' + v.start.split('-').reverse().join('/') + ' → ' + v.end.split('-').reverse().join('/') + ')') + '</option>';
            });
            $('body').append(
                '<div id="sp-lot-modal" style="display:none;position:fixed;inset:0;z-index:99999;background:rgba(0,0,0,.55);align-items:center;justify-content:center;">'
                + '<div style="background:#fff;border-radius:14px;padding:22px 26px;width:760px;max-width:94vw;max-height:92vh;overflow:auto;box-sizing:border-box;display:flex;flex-direction:column;box-shadow:0 8px 40px rgba(0,0,0,.22);">'
                + '<h3 style="margin:0 0 4px;font-size:17px;">🗓️ Annuler des cours par lot</h3>'
                + '<p style="margin:0 0 12px;font-size:13px;color:#6b7280;">Cochez les cours à annuler sur la période (ex. vacances : 1 semaine sur 2, ou 1 cours sur 2). Les cours non cochés sont maintenus.</p>'
                + '<div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:10px;">'
                + '<select id="sp-lot-vac" style="max-width:100%;">' + opts + '</select>'
                + '<input type="date" id="sp-lot-debut"> → <input type="date" id="sp-lot-fin">'
                + '<button type="button" id="sp-lot-charger" class="button">Afficher les cours</button></div>'
                + '<div id="sp-lot-raccourcis" style="display:none;gap:6px;flex-wrap:wrap;margin-bottom:8px;"></div>'
                + '<div id="sp-lot-liste" style="flex:1;overflow:auto;border:1px solid #e2e8f0;border-radius:8px;min-height:120px;max-height:46vh;flex-shrink:0;padding:4px 10px;font-size:13px;"><p style="color:#94a3b8;">Choisissez une période.</p></div>'
                + '<label style="display:block;font-size:13px;font-weight:600;margin:12px 0 4px;">Motif (repris dans le mail)</label>'
                + '<textarea id="sp-lot-motif" rows="2" style="width:100%;box-sizing:border-box;border:1px solid #e2e8f0;border-radius:8px;padding:8px 10px;font-size:13px;">' + CAL.esc(CAL.LOT_MOTIF_VACANCES) + '</textarea>'
                + '<label style="display:flex;align-items:center;gap:8px;margin-top:10px;font-size:13px;"><input type="checkbox" id="sp-lot-notifier" checked> 📧 Prévenir les adhérents : un seul email chacun, avec ses cours annulés et ses cours maintenus</label>'
                + '<div style="display:flex;justify-content:space-between;gap:10px;margin-top:16px;flex-wrap:wrap;">'
                + '<button type="button" id="sp-lot-fermer" style="background:#f1f5f9;border:none;border-radius:8px;padding:9px 18px;cursor:pointer;">Fermer</button>'
                + '<span style="display:flex;gap:8px;flex-wrap:wrap;">'
                + '<button type="button" id="sp-lot-retablir" style="display:none;background:#fff;border:1px solid #15803d;color:#15803d;border-radius:8px;padding:9px 16px;cursor:pointer;"></button>'
                + '<button type="button" id="sp-lot-annuler" disabled style="background:#ef4444;color:#fff;border:none;border-radius:8px;padding:9px 18px;font-weight:600;cursor:pointer;">🚫 Annuler 0 cours</button>'
                + '</span></div></div></div>'
            );
            $(document).on('change', '#sp-lot-vac', function () {
                var motif = $('#sp-lot-motif'), feries = this.value === 'feries';
                // Motif proposé selon le raccourci, seulement s'il n'a pas été modifié à la main.
                if (motif.val() === CAL.LOT_MOTIF_VACANCES || motif.val() === CAL.LOT_MOTIF_FERIES) {
                    motif.val(feries ? CAL.LOT_MOTIF_FERIES : CAL.LOT_MOTIF_VACANCES);
                }
                $('#sp-lot-debut, #sp-lot-fin').prop('disabled', feries);
                if (feries) { $('#sp-lot-debut, #sp-lot-fin').val(''); CAL.lotPrecocher = true; CAL.loadLot(); return; }
                var v = (CAL.vacances || [])[this.value];
                if (v) { $('#sp-lot-debut').val(v.start); $('#sp-lot-fin').val(v.end); CAL.loadLot(); }
            });
            $(document).on('click', '#sp-lot-charger', CAL.loadLot);
            $(document).on('click', '#sp-lot-fermer', function () { $('#sp-lot-modal').hide(); });
            $(document).on('click', '#sp-lot-modal', function (e) { if ($(e.target).is('#sp-lot-modal')) $('#sp-lot-modal').hide(); });
            $(document).on('change', '#sp-lot-liste input', function () {
                var $c = $(this);
                if ($c.hasClass('sp-lot-jour')) {
                    $('#sp-lot-liste input.sp-lot-cours[data-date="' + $c.data('date') + '"]:not(.sp-lot-deja)').prop('checked', this.checked);
                }
                CAL.majLotBoutons();
            });
            $(document).on('click', '.sp-lot-semaine', function () {
                var sem = $(this).data('sem'), $c = $('#sp-lot-liste input.sp-lot-cours[data-sem="' + sem + '"]:not(.sp-lot-deja)');
                var tout = $c.length && $c.filter(':checked').length === $c.length;
                $c.prop('checked', !tout);
                CAL.majLotBoutons();
            });
            $(document).on('click', '#sp-lot-annuler', function () { CAL.envoyerLot('annuler'); });
            $(document).on('click', '#sp-lot-retablir', function () { CAL.envoyerLot('retablir'); });
        },

        openLotModal: function () {
            CAL.initLotModal();
            $('#sp-lot-modal').css('display', 'flex');
        },

        /** Lundi de la semaine d'une date AAAA-MM-JJ (clé des raccourcis « semaine »). */
        lundiDe: function (ds) {
            var d = new Date(ds + 'T12:00:00'); d.setDate(d.getDate() - ((d.getDay() + 6) % 7));
            return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2);
        },

        loadLot: function () {
            var debut = $('#sp-lot-debut').val(), fin = $('#sp-lot-fin').val(), feries = CAL.lotFeries();
            if (!feries && (!debut || !fin || fin < debut)) { alert('Choisissez une date de début et une date de fin.'); return; }
            $('#sp-lot-liste').html('<p style="color:#94a3b8;">Chargement…</p>');
            $.post(SpCal.ajaxurl, { action: 'sp_cal_lot_occurrences', nonce: SpCal.nonce, debut: debut, fin: fin, feries: feries ? 1 : '' }, function (res) {
                if (!res.success) { $('#sp-lot-liste').html('<p style="color:#b91c1c;">' + CAL.esc(res.data || 'Erreur') + '</p>'); return; }
                CAL.lotCours = res.data.cours;
                CAL.renderLot();
            });
        },

        renderLot: function () {
            // Coche d'office seulement au premier affichage des jours fériés, pas au rechargement après une annulation.
            var cours = CAL.lotCours, html = '', jourCourant = '', semaines = [], feries = CAL.lotFeries() && CAL.lotPrecocher;
            CAL.lotPrecocher = false;
            if (!cours.length) {
                $('#sp-lot-liste').html('<p style="color:#94a3b8;">' + (CAL.lotFeries() ? 'Aucun cours ne tombe un jour férié d\'ici la fin de la saison.' : 'Aucun cours récurrent sur cette période.') + '</p>');
                $('#sp-lot-raccourcis').hide(); CAL.majLotBoutons(); return;
            }
            cours.forEach(function (c) {
                var sem = CAL.lundiDe(c.date);
                if (semaines.indexOf(sem) === -1) semaines.push(sem);
                if (c.date !== jourCourant) {
                    jourCourant = c.date;
                    var lib = new Date(c.date + 'T12:00:00').toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long' });
                    html += '<div style="margin:10px 0 4px;padding-top:6px;border-top:1px solid #f1f5f9;font-weight:700;">'
                        + '<label><input type="checkbox" class="sp-lot-jour" data-date="' + c.date + '"' + (feries ? ' checked' : '') + '> ' + CAL.esc(lib.charAt(0).toUpperCase() + lib.slice(1)) + '</label>'
                        + (c.ferie ? ' <span style="font-weight:400;font-size:12px;color:#b45309;background:#fef3c7;border-radius:6px;padding:1px 7px;">' + CAL.esc(c.ferie) + '</span>' : '')
                        + '</div>';
                }
                var h = (c.heure_debut || '') + (c.heure_fin ? ' – ' + c.heure_fin : '');
                // Jours fériés : tous les cours pas encore annulés sont cochés d'office (on décoche ceux à maintenir).
                html += '<label style="display:flex;gap:8px;align-items:center;padding:3px 0 3px 18px;' + (c.annule ? 'color:#94a3b8;' : '') + '">'
                    + '<input type="checkbox" class="sp-lot-cours' + (c.annule ? ' sp-lot-deja' : '') + '" data-date="' + c.date + '" data-slot="' + c.slot_id + '" data-sem="' + sem + '"' + (feries && !c.annule ? ' checked' : '') + '>'
                    + '<span style="min-width:96px;">' + CAL.esc(h) + '</span><span' + (c.annule ? ' style="text-decoration:line-through;"' : '') + '>' + CAL.esc(c.titre) + '</span>'
                    + (c.libelle ? '<span style="font-size:11px;color:#64748b;">' + CAL.esc(c.libelle) + '</span>' : '')
                    + (c.annule ? '<span style="font-size:11px;background:#fee2e2;color:#b91c1c;border-radius:6px;padding:1px 6px;">déjà annulé — cocher pour rétablir</span>' : '')
                    + '</label>';
            });
            $('#sp-lot-liste').html(html);
            var r = '';
            semaines.forEach(function (s) {
                r += '<button type="button" class="button button-small sp-lot-semaine" data-sem="' + s + '">Semaine du ' + s.split('-').reverse().slice(0, 2).join('/') + '</button>';
            });
            $('#sp-lot-raccourcis').html(r + '<span style="font-size:12px;color:#64748b;align-self:center;">(cocher / décocher toute la semaine)</span>').css('display', 'flex');
            CAL.majLotBoutons();
        },

        lotSelection: function (deja) {
            var out = [];
            $('#sp-lot-liste input.sp-lot-cours:checked').each(function () {
                if ($(this).hasClass('sp-lot-deja') === deja) out.push({ slot_id: $(this).data('slot'), date: $(this).data('date') });
            });
            return out;
        },

        majLotBoutons: function () {
            var a = CAL.lotSelection(false).length, r = CAL.lotSelection(true).length;
            $('#sp-lot-annuler').prop('disabled', !a).css('opacity', a ? 1 : .5).text('🚫 Annuler ' + a + ' cours');
            $('#sp-lot-retablir').toggle(r > 0).text('↩️ Rétablir ' + r + ' cours');
        },

        envoyerLot: function (quoi) {
            var sel = CAL.lotSelection(quoi === 'retablir'), notifier = $('#sp-lot-notifier').is(':checked');
            if (!sel.length) return;
            var feries = CAL.lotFeries();
            var msg = quoi === 'retablir'
                ? 'Rétablir ' + sel.length + ' cours ? (aucun email n\'est envoyé)'
                : 'Annuler ' + sel.length + ' cours ?' + (notifier
                    ? (feries ? '\nChaque adhérent concerné recevra un seul email avec ses cours annulés les jours fériés.' : '\nChaque adhérent concerné recevra un seul email avec ses cours annulés et ses cours maintenus.')
                    : '\nAucun email ne sera envoyé.');
            if (!confirm(msg)) return;
            $('#sp-lot-annuler, #sp-lot-retablir').prop('disabled', true);
            $.post(SpCal.ajaxurl, {
                action: quoi === 'retablir' ? 'sp_cal_lot_retablir' : 'sp_cal_lot_annuler',
                nonce: SpCal.nonce, debut: $('#sp-lot-debut').val(), fin: $('#sp-lot-fin').val(), feries: feries ? 1 : '',
                cours: JSON.stringify(sel), motif: $('#sp-lot-motif').val(), notifier: notifier ? 1 : ''
            }, function (res) {
                $('#sp-lot-retablir').prop('disabled', false);
                if (!res.success) { alert('Erreur : ' + res.data); CAL.majLotBoutons(); return; }
                if (quoi === 'retablir') alert('↩️ ' + res.data.retablis + ' cours rétabli(s).');
                else alert('🚫 ' + res.data.annules + ' cours annulé(s).' + (notifier ? '\n📧 ' + res.data.sent + ' adhérent(s) prévenu(s) par email.' + (res.data.en_file > 0 ? '\n⏳ Envoi étalé : ' + res.data.en_file + ' email(s) partiront dans les prochaines minutes (page 📨 Envois).' : '') : ''));
                CAL.loadMonth();
                CAL.loadLot();
            });
        },

        /* Badge "X annulation(s) en attente" dans le header calendrier */
        updatePendingBadge: function(count) {
            var $badge = $('#sp-annul-pending-badge');
            if (!count) { $badge.remove(); return; }
            if (!$badge.length) {
                $badge = $('<div id="sp-annul-pending-badge" style="'
                    +'display:inline-flex;align-items:center;gap:8px;'
                    +'background:#fef3c7;border:1px solid #fcd34d;border-radius:8px;'
                    +'padding:6px 14px;font-size:13px;color:#92400e;margin-left:12px;">'
                    +'<span id="sp-annul-pending-label"></span>'
                    +'<button id="sp-annul-send-groupee" style="background:#f59e0b;color:#fff;border:none;'
                    +'border-radius:6px;padding:4px 12px;font-size:12px;font-weight:600;cursor:pointer;">'
                    +'📨 Envoyer le récap</button>'
                    +'</div>');
                // Insérer dans le header du calendrier
                var $nav = $('#sp-cal-nav, .sp-cal-header, #sp-calendar-header').first();
                if ($nav.length) $nav.append($badge);
                else $('h1.wp-heading-inline').after($badge);
                $(document).on('click','#sp-annul-send-groupee', function(){
                    CAL.sendAnnulGroupee();
                });
            }
            $('#sp-annul-pending-label').text('📦 ' + count + ' annulation' + (count > 1 ? 's' : '') + ' en attente');
        },

        sendAnnulGroupee: function() {
            if (!confirm('Envoyer le récapitulatif des annulations groupées aux élèves concernés ?')) return;
            $.post(SpCal.ajaxurl, {
                action: 'sp_cal_send_annul_groupee',
                nonce:  SpCal.nonce,
            }, function(res){
                if (res.success) {
                    alert('✅ ' + (res.data.sent || 0) + ' email(s) envoyé(s).' + (res.data.en_file > 0 ? '\n⏳ Envoi étalé : ' + res.data.en_file + ' partiront dans les prochaines minutes (page 📨 Envois).' : ''));
                    CAL.updatePendingBadge(0);
                } else {
                    alert('Erreur : ' + res.data);
                }
            });
        },

        /* ═══════════════════════════════ FORMULAIRE ÉVÉNEMENT */
        openModalForm: function (date, ev) {
            CAL.currentDate=date; CAL.editingEvent=ev; CAL.presences={}; CAL.notes={};
            CAL.compEpreuves=[]; CAL.compEleves=[]; CAL.compResultats={};
            var isExamen      = ev && ev.type==='examen';
            var isCompetition = ev && ev.type==='competition';
            $('#sp-modal-title').text(ev ? 'Modifier l\'événement' : 'Ajouter un événement');
            $('#ev-titre').val(ev?ev.titre:'');
            $('#ev-date').val(date);
            // Normaliser le type : 'cours_recurrent' n'est pas une option du select → forcer 'cours'
            var displayType = ev ? (ev.type === 'cours_recurrent' ? 'cours' : ev.type) : 'cours';
            $('#ev-type').val(displayType);
			// Niveau compétition (visible uniquement pour type=competition)
			$('#ev-niveau').val(ev ? (ev.niveau || 'departemental') : 'departemental');
			$('#ev-niveau-wrap').toggle(displayType === 'competition');
			$('#ev-prepa-dan').val(ev ? (ev.prepa_dan || '') : '');
			$('#ev-prepa-dan-wrap').toggle(displayType !== 'cours');
			CAL.indicePrepaDan();
            $('#ev-debut').val(ev?CAL.toTimeInput(ev.heure_debut):'');
            $('#ev-fin').val(ev?CAL.toTimeInput(ev.heure_fin):'');
            CAL.renderCoursCategorieWrap(
                ev && ev.cours_discipline     ? ev.cours_discipline.split(',').map(function(s){ return s.trim(); }).filter(Boolean)     : [],
                ev && ev.cours_age_categories ? ev.cours_age_categories.split(',').map(function(s){ return s.trim(); }).filter(Boolean) : [],
                ev ? (ev.categorie || '') : ''
            );
            $('#ev-couleur').val(ev?ev.couleur:'#3B82F6');
            $('#ev-description').val(ev?(ev.description||''):'');
            $('#btn-delete-event').toggle(!!ev);
            // Document joint — si compétition passée avec palmarès configuré → lien palmarès
            if (ev && ev.document_url) {
                var palmaresBase = (SpCal && SpCal.palmaresUrl) ? SpCal.palmaresUrl : '';
                var isCompPast   = ev.type === 'competition' && ev.date < CAL.todayStr;
                var linkUrl      = (isCompPast && palmaresBase)
                                   ? palmaresBase.replace(/#.*$/, '') + '#competition-' + ev.id
                                   : ev.document_url;
                var linkLabel    = (isCompPast && palmaresBase)
                                   ? '🏆 Voir les résultats'
                                   : '📄 ' + (ev.document_nom || 'document');
                $('#doc-current-link').attr('href', linkUrl)
                    .attr('download', (isCompPast && palmaresBase) ? null : '')
                    .attr('target', (isCompPast && palmaresBase) ? '_self' : '_blank')
                    .text(linkLabel);
                $('#doc-current').show();
            } else {
                $('#doc-current').hide();
            }
            $('#ev-document').val('');
            // Tabs : visibilité selon le type
            // Présences : actif pour cours ponctuel ET cours récurrent (materialisé à la volée par PHP)
            var presDisabled = !ev || isExamen || isCompetition;
            $('#tab-presences-btn').prop('disabled', presDisabled).toggle(!isExamen && !isCompetition);
            // Si l'event a déjà un vrai ID entier (ponctuel ou récurrent matérialisé), on peut accéder aux présences immédiatement
            if (ev && !isExamen && !isCompetition) {
                var hasRealId = Number.isInteger(ev.id) || (typeof ev.id === 'number' && ev.id > 0);
                $('#tab-presences-btn').prop('disabled', false);
            }
            $('#tab-examen-btn').prop('disabled', !ev||!isExamen).toggle(!!isExamen);
            $('#tab-competition-btn').prop('disabled', !ev||!isCompetition).toggle(!!isCompetition);
            // Sondage : visible pour tout événement existant non-cours
            var showSondage = !!ev && ev.type !== 'cours' && ev.type !== 'cours_recurrent' && ev.type !== 'annulation';
            $('#tab-sondage-btn').prop('disabled', !showSondage).toggle(showSondage);
            $('#exam-apply-bar').hide(); $('#exam-apply-msg').hide();
            // ── Champs inscription ──────────────────────────────────────
            CAL.injectInscriptionFields();
            var showInsc = (displayType !== 'cours' && displayType !== 'annulation' && displayType !== 'cours_recurrent');
            $('#insc-section').toggle(showInsc);
            if (showInsc) {
                var inscActif = ev && ev.inscriptions_actives ? true : false;
                $('#ev-insc-actives').prop('checked', inscActif);
                $('#insc-options').toggle(inscActif);
                var ages_saved = (ev && ev.inscriptions_age_categories) ? ev.inscriptions_age_categories.split(',').map(function(s){return s.trim();}).filter(Boolean) : [];
                var disc_saved = (ev && ev.inscriptions_categories)     ? ev.inscriptions_categories.split(',').map(function(s){return s.trim();}).filter(Boolean) : [];
                CAL.populateInscCats({discipline: CAL.catsSaisie, age: CAL.catsSaisieAge||[]}, disc_saved, ages_saved);
                CAL.inscExtraIds = (ev && ev.inscriptions_extra_eleves)
                    ? ev.inscriptions_extra_eleves.split(',').map(function(s){ return parseInt(s.trim(), 10); }).filter(function(n){ return !isNaN(n); })
                    : [];
                $('#ev-insc-extra-search').val('');
                $('#ev-insc-extra-results').hide().empty();
                if (CAL.elevesPourCiblage === null) CAL.loadElevesPourCiblage(); else CAL.renderExtraChips();
                $('#ev-insc-deadline').val(ev && ev.inscriptions_deadline ? ev.inscriptions_deadline : '');
                $('#ev-insc-message').val(ev && ev.inscriptions_message ? ev.inscriptions_message : '');
                // Lien liste + bouton envoi : visibles si inscriptions activées ET event sauvegardé
                var evId = ev ? (Number.isInteger(ev.id) || (typeof ev.id === 'number') ? ev.id : 0) : 0;
                var hasId = evId > 0;
                if (inscActif && hasId) {
                    var inscUrl = (typeof ajaxurl !== 'undefined' ? ajaxurl.replace('admin-ajax.php', '') : '') + 'admin.php?page=sp-cal-inscriptions&event_id=' + evId;
                    $('#insc-voir-link').attr('href', inscUrl).show();
                    $('#insc-send-wrap').show();
                    $('#insc-send-btn').data('event-id', evId);
                    if (ev.inscriptions_envoye) {
                        $('#insc-send-btn').text('🔁 Renvoyer aux non-répondants');
                    } else {
                        $('#insc-send-btn').text('📨 Envoyer les invitations');
                    }
                    $('#insc-send-result').hide().text('');
                } else {
                    $('#insc-voir-link').hide();
                    $('#insc-send-wrap').hide();
                    $('#insc-send-result').hide().text('');
                }
            }
            // ── Fin champs inscription ───────────────────────────────────────
            CAL.switchTab('details');
            CAL.showView('form');
            $('#sp-event-modal').addClass('open');
        },

        /* ═══════════════════════════════ TABS */
        switchTab: function (tab) {
            CAL.activeTab = tab;
            $('.sp-tab-btn').removeClass('active').filter('[data-tab="'+tab+'"]').addClass('active');
            $('.sp-tab-content').removeClass('active');
            $('#tab-'+tab).addClass('active');
            if (tab==='presences'   && CAL.editingEvent) CAL.loadPresences();
            if (tab==='examen'      && CAL.editingEvent) CAL.loadExamen();
            if (tab==='competition' && CAL.editingEvent) CAL.loadComp();
            if (tab==='sondage'     && CAL.editingEvent) CAL.loadSondage();
        },

        /* ═══════════════════════════════ RACCOURCI PRÉSENCES */

        /**
         * Ouvre directement l'onglet Présences pour un cours donné.
         * Fonctionne pour les cours récurrents (non encore en DB) ET les cours ponctuels.
         */
        openPresencesForEvent: function (ev) {
            CAL.openModalForm(CAL.currentDate, ev);
            // Attendre que la modale soit prête puis switcher sur l'onglet présences
            var tries = 0;
            var wait = setInterval(function(){
                tries++;
                if (!$('#tab-presences-btn').prop('disabled') || tries > 20) {
                    clearInterval(wait);
                    CAL.switchTab('presences');
                }
            }, 80);
        },

        /**
         * Affiche la vue de sélection de cours (pick view) avec les cours du jour.
         * L'utilisateur clique sur un cours → ouverture directe des présences.
         */
        showPickView: function (dayEvs) {
            var html = '';
            dayEvs.forEach(function(ev){
                var heure = ev.heure_debut ? (ev.heure_debut + (ev.heure_fin ? ' – ' + ev.heure_fin : '')) : '';
                var icon  = ev.type === 'cours_recurrent' ? '🔄' : '⚡';
                var color = CAL.resolveColor(ev.categorie, ev.type === 'cours_recurrent' ? '#3B82F6' : '#7c3aed');
                html += '<div class="sp-pick-item" data-ev-id="' + CAL.esc(String(ev.id)) + '" style="border-left:4px solid ' + color + ';">'
                    + '<div class="sp-pick-icon">' + icon + '</div>'
                    + '<div class="sp-pick-info">'
                    +   '<div class="sp-pick-titre">' + CAL.esc(ev.titre) + '</div>'
                    +   (heure ? '<div class="sp-pick-heure">' + CAL.esc(heure) + '</div>' : '')
                    +   (ev.categorie ? '<div class="sp-pick-cat">' + CAL.esc(ev.categorie) + '</div>' : '')
                    + '</div>'
                    + '<div class="sp-pick-arrow">→</div>'
                    + '</div>';
            });
            $('#pick-list').html(html);

            // Délégation : clic sur un cours de la pick-list
            $('#pick-list').off('click.pick').on('click.pick', '.sp-pick-item', function(){
                var evId = $(this).data('ev-id');
                var ev   = CAL.events.find(function(e){ return String(e.id) === String(evId); });
                if (ev) CAL.openPresencesForEvent(ev);
            });

            CAL.showView('pick');
            $('#sp-event-modal').addClass('open');
        },

        /* ═══════════════════════════════ PRÉSENCES */
        loadPresences: function () {
            if (!CAL.editingEvent) return;
            $('#pres-loading').show(); $('#pres-list').empty();

            // Déterminer si on a déjà un vrai ID entier (matérialisation existante ou event ponctuel)
            // ou si on doit passer slot_id+date pour que PHP crée l'event à la volée.
            var evId     = CAL.editingEvent.id;
            var hasRealId = Number.isInteger(evId) || (typeof evId === 'number' && evId > 0);

            var postData = { action:'sp_cal_get_presences', nonce:SpCal.nonce, event_id: hasRealId ? evId : 0 };
            if (!hasRealId && CAL.editingEvent.slot_id) {
                postData.slot_id = CAL.editingEvent.slot_id;
                postData.date    = CAL.editingEvent.date;
            }

            $.post(SpCal.ajaxurl, postData, function(res){
                $('#pres-loading').hide();
                if (!res.success) return;
                // Si PHP a créé l'event à la volée, mettre à jour l'id local
                if (res.data.event_id && !hasRealId) {
                    CAL.editingEvent.id     = res.data.event_id;
                    CAL.editingEvent.mat_id = res.data.event_id;
                    $('#tab-presences-btn').prop('disabled', false);
                }
                CAL.elevesAll=res.data.eleves; CAL.elevesByGroup=res.data.grouped; CAL.catsSaisie=res.data.cats_saisie||[];
                res.data.eleves.forEach(function(el){ if(el.present!==null) CAL.presences[el.id]=el.present; });
                var opts='<option value="">— Tous les groupes —</option>';
                CAL.catsSaisie.forEach(function(c){ opts+='<option value="'+CAL.esc(c)+'">'+CAL.esc(CAL.discLabel(c))+'</option>'; });
                $('#pres-flt-saisie').html(opts).val('');
                CAL.renderPresences();
            });
        },
        renderPresences: function () {
            var html='';
            Object.keys(CAL.elevesByGroup).sort().forEach(function(cat){
                html+='<div class="sp-pres-group-title">'+CAL.esc(cat)+' ('+CAL.elevesByGroup[cat].length+')</div>';
                CAL.elevesByGroup[cat].forEach(function(el){
                    var ch=CAL.presences[el.id]===1?'checked':'', fn=el.nom+' '+el.prenom, saisie=el.categorie_saisie||'';
                    html+='<label class="sp-pres-row" data-name="'+CAL.esc(fn.toLowerCase())+'" data-saisie="'+CAL.esc(saisie)+'">'
                        +'<input type="checkbox" value="'+el.id+'" '+ch+'>'
                        +'<span class="sp-pres-name">'+CAL.esc(fn)+'</span>'
                        +(saisie?'<span class="sp-pres-saisie-badge">'+CAL.esc(CAL.discLabel(saisie))+'</span>':'')
                        +(el.grade?'<span class="sp-pres-grade">'+CAL.esc(el.grade)+'</span>':'')
                        +'</label>';
                });
            });
            if (!html) html='<p style="text-align:center;color:#888;padding:20px;">Aucun élève.</p>';
            $('#pres-list').html(html);
            CAL.updatePresCount();
            $('#pres-list').off('change').on('change','input[type="checkbox"]',function(){
                CAL.presences[+$(this).val()]=$(this).prop('checked')?1:0; CAL.updatePresCount();
            });
        },
        applyPresFilter: function () {
            var q=$('#pres-search').val(), saisie=$('#pres-flt-saisie').val();
            $('#pres-list .sp-pres-row').each(function(){
                $(this).toggle((!q||spTrouve($(this).data('name'),q))&&(!saisie||$(this).data('saisie')===saisie));
            });
            $('#pres-list .sp-pres-group-title').each(function(){
                $(this).toggle($(this).nextUntil('.sp-pres-group-title').filter(':visible').length>0);
            });
        },
        updatePresCount: function () {
            var n=Object.values(CAL.presences).filter(function(v){return v===1;}).length, t=CAL.elevesAll.length;
            if(t>0) $('#pres-count').show().text(n+'/'+t);
        },

        /* ═══════════════════════════════ EXAMEN / PASSAGE DE GRADE */
        loadExamen: function () {
            if (!CAL.editingEvent) return;
            $('#exam-loading').show(); $('#exam-list').empty();
            $.post(SpCal.ajaxurl,{action:'sp_cal_get_presences',nonce:SpCal.nonce,event_id:CAL.editingEvent.id},function(res){
                $('#exam-loading').hide();
                if (!res.success) return;
                CAL.elevesAll=res.data.eleves; CAL.catsSaisie=res.data.cats_saisie||[];
                res.data.eleves.forEach(function(el){
                    if(el.present!==null) CAL.presences[el.id]=el.present;
                    if(el.note)          CAL.notes[el.id]=el.note;
                });
                var opts='<option value="">— Tous les groupes —</option>';
                CAL.catsSaisie.forEach(function(c){ opts+='<option value="'+CAL.esc(c)+'">'+CAL.esc(CAL.discLabel(c))+'</option>'; });
                $('#exam-flt-saisie').html(opts).val('');
                CAL.renderExamen();
            });
        },
        renderExamen: function () {
            var html='', grouped={};
            CAL.elevesAll.forEach(function(el){
                var cat=el.categorie_age||'Sans catégorie';
                if(!grouped[cat]) grouped[cat]=[];
                grouped[cat].push(el);
            });
            Object.keys(grouped).sort().forEach(function(cat){
                html+='<div class="sp-pres-group-title">'+CAL.esc(cat)+'</div>';
                grouped[cat].forEach(function(el){
                    var ch=CAL.presences[el.id]===1?'checked':'', noteVal=CAL.notes[el.id]||'';
                    var fn=el.nom+' '+el.prenom, saisie=el.categorie_saisie||'';
                    html+='<div class="sp-exam-row" data-name="'+CAL.esc(fn.toLowerCase())+'" data-saisie="'+CAL.esc(saisie)+'">'
                        +'<input type="checkbox" class="sp-exam-chk" value="'+el.id+'" '+ch+' title="Candidat">'
                        +'<span class="sp-pres-name">'+CAL.esc(fn)+'</span>'
                        +(saisie?'<span class="sp-pres-saisie-badge">'+CAL.esc(CAL.discLabel(saisie))+'</span>':'')
                        +'<span class="sp-pres-grade sp-exam-grade-current" title="Grade actuel">'+CAL.esc(el.grade||'—')+'</span>'
                        +'<span class="sp-exam-arrow">→</span>'
                        +'<input type="text" class="sp-exam-note sp-input" value="'+CAL.esc(noteVal)+'" placeholder="Grade obtenu…" data-id="'+el.id+'">'
                        +'</div>';
                });
            });
            if (!html) html='<p style="text-align:center;color:#888;padding:20px;">Aucun élève.</p>';
            $('#exam-list').html(html);
            CAL.updateExamCount();
            $('#exam-list').off('change input')
                .on('change','.sp-exam-chk',function(){
                    CAL.presences[+$(this).val()]=$(this).prop('checked')?1:0; CAL.updateExamCount();
                })
                .on('input','.sp-exam-note',function(){
                    var id=+$(this).data('id'), v=$(this).val().trim();
                    CAL.notes[id]=v;
                    if(v){ CAL.presences[id]=1; $(this).closest('.sp-exam-row').find('.sp-exam-chk').prop('checked',true); CAL.updateExamCount(); }
                    $('#exam-apply-bar').toggle(Object.values(CAL.notes).some(function(n){return n&&n.trim();}));
                });
        },
        applyExamFilter: function () {
            var q=$('#exam-search').val(), saisie=$('#exam-flt-saisie').val();
            $('#exam-list .sp-exam-row').each(function(){
                $(this).toggle((!q||spTrouve($(this).data('name'),q))&&(!saisie||$(this).data('saisie')===saisie));
            });
            $('#exam-list .sp-pres-group-title').each(function(){
                $(this).toggle($(this).nextUntil('.sp-pres-group-title').filter(':visible').length>0);
            });
        },
        updateExamCount: function () {
            var n=Object.values(CAL.presences).filter(function(v){return v===1;}).length;
            if(n>0) $('#exam-count').show().text(n); else $('#exam-count').hide();
        },
        applyGrades: function () {
            if (!CAL.editingEvent) return;
            if (!Object.values(CAL.notes).some(function(n){return n&&n.trim();})) { alert('Aucun grade saisi.'); return; }
            if (!confirm('Appliquer les grades saisis aux fiches élèves ?\nCette action met à jour le grade actuel dans la base.')) return;
            var btn=$('#btn-apply-grades').prop('disabled',true).text('Sauvegarde…');
            CAL.savePresencesWithNotes(CAL.editingEvent.id, function(){
                $.post(SpCal.ajaxurl,{action:'sp_cal_apply_grades',nonce:SpCal.nonce,event_id:CAL.editingEvent.id},function(res){
                    btn.prop('disabled',false).text('✅ Appliquer les grades aux fiches élèves');
                    if(res.success){ $('#exam-apply-msg').text(res.data.msg).show(); setTimeout(function(){$('#exam-apply-msg').fadeOut();},4000); }
                    else alert('Erreur : '+res.data);
                });
            });
        },

        /* ═══════════════════════════════ SAUVEGARDER ÉVÉNEMENT */
        saveEvent: function () {
            var titre=$('#ev-titre').val().trim(), date=$('#ev-date').val().trim();
            if(!titre||!date){alert('Titre et date requis.');return;}

            // Récupérer le vrai event_id entier si disponible
            // Pour un cours récurrent : l'id peut être une string "slot_X_YYYYMMDD"
            // Dans ce cas on passe event_id=0 + slot_id + date pour que PHP retrouve
            // ou crée la matérialisation sans en recréer une deuxième.
            var ev       = CAL.editingEvent;
            var rawId    = ev ? ev.id : 0;
            var hasRealId = rawId && (typeof rawId === 'number' || /^\d+$/.test(String(rawId)));
            var eventId  = hasRealId ? parseInt(rawId, 10) : 0;
            var slotId   = (ev && ev.slot_id) ? parseInt(ev.slot_id, 10) : 0;

            var coursDiscipline = []; $('#ev-categorie-wrap .sp-ev-disc-cb:checked').each(function(){ coursDiscipline.push($(this).val()); });
            var coursAge        = []; $('#ev-categorie-wrap .sp-ev-age-cb:checked').each(function(){ coursAge.push($(this).val()); });

            var btn=$('#btn-save-event').prop('disabled',true).text('Enregistrement…');
            $.post(SpCal.ajaxurl,{
                action:'sp_cal_save_event', nonce:SpCal.nonce,
                event_id:  eventId,
                slot_id:   slotId,
                date:      date,
                heure_debut: $('#ev-debut').val(),
                heure_fin:   $('#ev-fin').val(),
                titre:       titre,
                cours_discipline:     coursDiscipline.join(','),
                cours_special:        $('#ev-cours-special').val() || '',
                cours_age_categories: coursAge.join(','),
                couleur:     $('#ev-couleur').val(),
                type:        $('#ev-type').val(),
                // Niveau de la compétition : n'était jamais envoyé, toute compétition repassait en « départemental » (28/11/2026).
                niveau:      $('#ev-type').val() === 'competition' ? ($('#ev-niveau').val() || 'departemental') : '',
                prepa_dan:   $('#ev-type').val() === 'cours' ? '' : ($('#ev-prepa-dan').val() || ''),
                description: $('#ev-description').val().trim(),
                inscriptions_actives:  ($('#ev-insc-actives').length && $('#ev-insc-actives').prop('checked')) ? 1 : 0,
                inscriptions_categories: (function(){
                    var checked = [];
                    $('#ev-insc-cats-wrap .sp-insc-disc-cb:checked').each(function(){ checked.push($(this).val()); });
                    return checked.join(',');
                })(),
                inscriptions_age_categories: (function(){
                    var checked = [];
                    $('#ev-insc-cats-wrap .sp-insc-age-cb:checked').each(function(){ checked.push($(this).val()); });
                    return checked.join(',');
                })(),
                inscriptions_public:   '',
                inscriptions_extra_eleves: CAL.inscExtraIds.join(','),
                inscriptions_deadline: $('#ev-insc-deadline').length ? $('#ev-insc-deadline').val()       : '',
                inscriptions_message:  $('#ev-insc-message').length  ? $('#ev-insc-message').val().trim() : ''
            },function(res){
                btn.prop('disabled',false).text('Enregistrer');
                if(!res.success){alert('Erreur : '+res.data);return;}
                var evId=(res.data&&res.data.id)||(ev&&ev.id);
                // Mettre à jour l'id local avec le vrai id retourné par PHP
                if(res.data&&res.data.id) {
                    if(ev) ev.id = res.data.id;
                }
                // Mettre a jour ev en memoire pour la prochaine ouverture
                if(ev) {
                    var _disc = []; $('#ev-insc-cats-wrap .sp-insc-disc-cb:checked').each(function(){ _disc.push($(this).val()); });
                    var _age  = []; $('#ev-insc-cats-wrap .sp-insc-age-cb:checked').each(function(){ _age.push($(this).val()); });
                    ev.inscriptions_categories     = _disc.join(',');
                    ev.inscriptions_age_categories = _age.join(',');
                    ev.inscriptions_deadline       = $('#ev-insc-deadline').val();
                    ev.inscriptions_message        = $('#ev-insc-message').val().trim();
                    ev.inscriptions_actives        = $('#ev-insc-actives').prop('checked') ? 1 : 0;
                }
                // Après save : si inscriptions actives, afficher lien + bouton sans fermer
                var inscActif = $('#ev-insc-actives').length && $('#ev-insc-actives').prop('checked');
                if (evId && inscActif) {
                    var inscUrl = (typeof ajaxurl !== 'undefined' ? ajaxurl.replace('admin-ajax.php','') : '') + 'admin.php?page=sp-cal-inscriptions&event_id=' + evId;
                    $('#insc-voir-link').attr('href', inscUrl).show();
                    $('#insc-send-btn').data('event-id', evId).show();
                    $('#insc-send-wrap').show();
                }
                var hasData=Object.keys(CAL.presences).length>0||Object.keys(CAL.notes).length>0;
                if(evId&&hasData){ CAL.savePresencesWithNotes(evId,function(){CAL.closeModal();CAL.loadMonth();}); }
                else { CAL.closeModal(); CAL.loadMonth(); }
            }).fail(function(){ btn.prop('disabled',false).text('Enregistrer'); });
        },
        savePresencesWithNotes: function (evId, cb) {
            $.post(SpCal.ajaxurl,{
                action:'sp_cal_save_presences',nonce:SpCal.nonce,event_id:evId,
                presences:JSON.stringify(CAL.presences),notes:JSON.stringify(CAL.notes)
            },function(){ if(cb) cb(); });
        },

        /* ═══════════════════════════════ SUPPRIMER ÉVÉNEMENT */
        deleteEvent: function () {
            if(!CAL.editingEvent) return;
            if(!confirm('Supprimer cet événement ?')) return;
            $.post(SpCal.ajaxurl,{action:'sp_cal_delete_event',nonce:SpCal.nonce,event_id:CAL.editingEvent.id},function(res){
                if(res.success){CAL.closeModal();CAL.loadMonth();}
            });
        },

        /* ═══════════════════════════════ COMPÉTITION */

        loadComp: function () {
            if (!CAL.editingEvent) return;
            $('#comp-loading').show();
            $('#comp-epreuves-list').empty();
            $('#comp-resultats-list').empty();
            $.post(SpCal.ajaxurl, {
                action: 'sp_cal_get_comp', nonce: SpCal.nonce,
                event_id: CAL.editingEvent.id
            }, function(res) {
                $('#comp-loading').hide();
                if (!res.success) return;
                CAL.compEleves    = res.data.eleves   || [];
                CAL.compEpreuves  = res.data.epreuves || [];
                // Copier les résultats existants dans l'état d'édition
                CAL.compResultats = {};
                CAL.compEpreuves.forEach(function(ep){
                    CAL.compResultats[ep.id] = JSON.parse(JSON.stringify(ep.resultats || {}));
                });
                // Filtre catégorie saisie
                var cats = [];
                CAL.compEleves.forEach(function(el){
                    if (el.categorie_saisie && cats.indexOf(el.categorie_saisie)===-1) cats.push(el.categorie_saisie);
                });
                var opts = '<option value="">— Tous —</option>';
                cats.forEach(function(c){ opts += '<option value="'+CAL.esc(c)+'">'+CAL.esc(CAL.discLabel(c))+'</option>'; });
                $('#comp-flt-saisie').html(opts);
                CAL.renderCompEpreuves();
                CAL.renderCompResultats();
            });
        },

        renderCompEpreuves: function () {
            var html = '';
            if (!CAL.compEpreuves.length) {
                html = '<div style="color:#9ca3af;font-size:12px;padding:8px 0;">Aucune épreuve. Ajoutez-en jusqu\'à 6.</div>';
            } else {
                // En-tête colonnes
                html += '<div class="sp-comp-ep-header">'
                    + '<span class="sp-comp-ep-ordre">#</span>'
                    + '<span style="flex:1.4;font-size:11px;font-weight:600;color:#6b7280;text-transform:uppercase;letter-spacing:.4px;">Nom de l\'épreuve</span>'
                    + '<span style="flex:1;font-size:11px;font-weight:600;color:#6b7280;text-transform:uppercase;letter-spacing:.4px;">Modalité</span>'
                    + '<span style="width:28px;"></span>'
                    + '</div>';
                CAL.compEpreuves.forEach(function(ep, i){
                    html += '<div class="sp-comp-ep-row" data-idx="'+i+'">'
                        +'<span class="sp-comp-ep-ordre">'+(i+1)+'</span>'
                        +'<input type="text" class="sp-input sp-comp-ep-nom" value="'+CAL.esc(ep.nom)+'" placeholder="ex : Combat, Kata…" data-idx="'+i+'" style="flex:1.4;height:30px;">'
                        +'<input type="text" class="sp-input sp-comp-ep-modalite" value="'+CAL.esc(ep.modalite||'')+'" placeholder="ex : Individuel, Duo…" data-idx="'+i+'" style="flex:1;height:30px;">'
                        +'<span class="sp-comp-ep-del" role="button" data-idx="'+i+'" title="Supprimer" style="cursor:pointer;color:#ef4444;font-size:16px;padding:0 4px;">✕</span>'
                        +'</div>';
                });
            }
            $('#comp-epreuves-list').html(html)
                .off('input').on('input', '.sp-comp-ep-nom', function(){
                    var idx = parseInt($(this).data('idx'), 10);
                    if (CAL.compEpreuves[idx]) CAL.compEpreuves[idx].nom = $(this).val();
                })
                .on('input', '.sp-comp-ep-modalite', function(){
                    var idx = parseInt($(this).data('idx'), 10);
                    if (CAL.compEpreuves[idx]) CAL.compEpreuves[idx].modalite = $(this).val();
                })
                .off('click').on('click', '.sp-comp-ep-del', function(){
                    var idx = parseInt($(this).data('idx'), 10);
                    CAL.compEpreuves.splice(idx, 1);
                    CAL.compEpreuves.forEach(function(ep,i){ ep.ordre = i+1; });
                    CAL.renderCompEpreuves();
                    CAL.renderCompResultats();
                });
        },

        renderCompResultats: function () {
            if (!CAL.compEpreuves.length) {
                $('#comp-resultats-list').html('<div style="color:#9ca3af;font-size:12px;padding:8px 0;">Définissez d\'abord les épreuves.</div>');
                return;
            }
            var saisie = $('#comp-flt-saisie').val() || '';
            var eleves = saisie ? CAL.compEleves.filter(function(el){ return el.categorie_saisie === saisie; }) : CAL.compEleves;
            if (!eleves.length) { $('#comp-resultats-list').html('<div style="color:#9ca3af;font-size:12px;padding:8px 0;">Aucun élève.</div>'); return; }

            // En-tête colonnes épreuves
            var html = '<table class="sp-comp-table"><thead><tr>'
                +'<th class="sp-comp-th-name">Élève</th>';
            CAL.compEpreuves.forEach(function(ep){
                var sub = ep.modalite ? '<br><span class="sp-comp-ep-mod">'+CAL.esc(ep.modalite)+'</span>' : '';
                html += '<th class="sp-comp-th-ep">'+CAL.esc(ep.nom)+sub+'</th>';
            });
            html += '</tr></thead><tbody>';

            eleves.forEach(function(el){
                html += '<tr><td class="sp-comp-td-name">'+CAL.esc(el.nom)+'<br><span class="sp-comp-cat">'+CAL.esc(el.categorie_age||'')+'</span></td>';
                CAL.compEpreuves.forEach(function(ep){
                    if (!ep.id) { html += '<td class="sp-comp-td-res"><span style="color:#ccc;font-size:11px;">—</span></td>'; return; }
                    var res  = (CAL.compResultats[ep.id] && CAL.compResultats[ep.id][el.id]) || {};
                    var med  = res.medaille || '';
                    var score= res.score    || '';
                    html += '<td class="sp-comp-td-res">'
                        +'<div class="sp-comp-med-btns">'
                        +'<span class="sp-comp-med'+(med==='or'?' active':'')+'" role="button" data-ep="'+ep.id+'" data-el="'+el.id+'" data-val="or" title="Or">🥇</span>'
                        +'<span class="sp-comp-med'+(med==='argent'?' active':'')+'" role="button" data-ep="'+ep.id+'" data-el="'+el.id+'" data-val="argent" title="Argent">🥈</span>'
                        +'<span class="sp-comp-med'+(med==='bronze'?' active':'')+'" role="button" data-ep="'+ep.id+'" data-el="'+el.id+'" data-val="bronze" title="Bronze">🥉</span>'
                        +'<span class="sp-comp-med'+(med===''?' active':'')+'" role="button" data-ep="'+ep.id+'" data-el="'+el.id+'" data-val="" title="Effacer">✕</span>'
                        +'</div>'
                        +'<input type="text" class="sp-comp-score sp-input" value="'+CAL.esc(score)+'" placeholder="Score…" data-ep="'+ep.id+'" data-el="'+el.id+'">'
                        +'</td>';
                });
                html += '</tr>';
            });
            html += '</tbody></table>';

            $('#comp-resultats-list').html(html)
                .off('click').on('click', '.sp-comp-med', function(){
                    var epId = parseInt($(this).data('ep'), 10);
                    var elId = parseInt($(this).data('el'), 10);
                    var val  = $(this).data('val');
                    if (!CAL.compResultats[epId]) CAL.compResultats[epId] = {};
                    if (!CAL.compResultats[epId][elId]) CAL.compResultats[epId][elId] = {medaille:'', score:''};
                    CAL.compResultats[epId][elId].medaille = val;
                    // Mettre à jour l'affichage de la ligne
                    $(this).closest('.sp-comp-med-btns').find('.sp-comp-med').removeClass('active');
                    $(this).addClass('active');
                })
                .off('input').on('input', '.sp-comp-score', function(){
                    var epId = parseInt($(this).data('ep'), 10);
                    var elId = parseInt($(this).data('el'), 10);
                    if (!CAL.compResultats[epId]) CAL.compResultats[epId] = {};
                    if (!CAL.compResultats[epId][elId]) CAL.compResultats[epId][elId] = {medaille:'', score:''};
                    CAL.compResultats[epId][elId].score = $(this).val();
                });
        },

        /* ═══════════════════════════════ SONDAGE POST-ÉVÉNEMENT */
        loadSondage: function () {
            var ev = CAL.editingEvent;
            if (!ev) return;
            $('#sondage-loading').show();
            $('#sondage-wrap').hide();
            $.post(SpCal.ajaxurl, {
                action:   'sp_load_sondage',
                nonce:    SpCal.nonce,
                event_id: ev.id,
            }, function(resp) {
                $('#sondage-loading').hide();
                if (!resp.success) return;
                var data = resp.data;
                if (data.envoye) {
                    $('#sondage-edit-zone').hide();
                    $('#sondage-resultats-zone').show();
                    CAL.renderSondageResultats(data.resultats);
                    $('#sondage-wrap').show();
                } else {
                    $('#sondage-edit-zone').show();
                    $('#sondage-resultats-zone').hide();
                    $('#sondage-questions-list').empty();
                    (data.questions || []).forEach(function(q, i) {
                        $('#sondage-questions-list').append(CAL.sondageQuestionRow(i, q.type, q.question, q.obligatoire));
                    });
                    $('#btn-sondage-save').data('sondage-id', data.sondage_id);
                    // Stocker pour loadSondageEleves
                    CAL.sondageInscActives = data.inscriptions_actives || 0;
                    CAL.sondageInscMap     = data.insc_map || {};
                    CAL.loadSondageEleves();
                }
            });
        },

        loadSondageEleves: function () {
            var ev = CAL.editingEvent;
            $('#sondage-eleves-loading').show();
            $('#sondage-eleves-list').empty();
            $.post(SpCal.ajaxurl, {
                action:   'sp_cal_get_presences',
                nonce:    SpCal.nonce,
                event_id: ev.id,
            }, function(res) {
                $('#sondage-eleves-loading').hide();
                if (!res.success || !res.data.eleves || !res.data.eleves.length) {
                    $('#sondage-eleves-list').html('<p style="color:#9ca3af;font-size:12px;">Aucun élève trouvé.</p>');
                    $('#sondage-wrap').show();
                    return;
                }

                var eleves          = res.data.eleves;
                var inscActives     = CAL.sondageInscActives || 0;
                var inscMap         = CAL.sondageInscMap     || {};

                var html = '<div style="display:flex;gap:8px;margin-bottom:6px;">'
                    + '<span id="btn-sondage-check-all"  role="button" style="font-size:11px;color:#1d4ed8;cursor:pointer;text-decoration:underline;">Tout cocher</span>'
                    + ' · '
                    + '<span id="btn-sondage-check-none" role="button" style="font-size:11px;color:#1d4ed8;cursor:pointer;text-decoration:underline;">Tout décocher</span>'
                    + '</div>';

                eleves.forEach(function(el) {
                    var nom      = CAL.esc((el.nom || '') + ' ' + (el.prenom || ''));
                    var reponse  = inscMap[ el.id ] || null;
                    // Pré-coché : oui si pas d'inscriptions, ou si réponse = 'oui'
                    var checked  = inscActives ? (reponse === 'oui') : true;
                    // Badge statut
                    var badge = '';
                    if ( inscActives ) {
                        if      ( reponse === 'oui' )         badge = '<span style="font-size:10px;background:#dcfce7;color:#15803d;border-radius:4px;padding:1px 5px;margin-left:4px;">✓ inscrit</span>';
                        else if ( reponse === 'non' )          badge = '<span style="font-size:10px;background:#fee2e2;color:#b91c1c;border-radius:4px;padding:1px 5px;margin-left:4px;">✗ décliné</span>';
                        else if ( reponse === 'en_attente' )   badge = '<span style="font-size:10px;background:#fef9c3;color:#a16207;border-radius:4px;padding:1px 5px;margin-left:4px;">⏳ en attente</span>';
                        else                                   badge = '<span style="font-size:10px;background:#f3f4f6;color:#9ca3af;border-radius:4px;padding:1px 5px;margin-left:4px;">— non invité</span>';
                    }
                    html += '<label style="display:flex;align-items:center;gap:6px;padding:3px 0;font-size:13px;cursor:pointer;">'
                        + '<input type="checkbox" class="sp-sondage-eleve-chk" value="' + el.id + '" ' + (checked ? 'checked' : '') + '>'
                        + '<span>' + nom + '</span>'
                        + (el.grade ? '<span style="font-size:11px;color:#9ca3af;">' + CAL.esc(el.grade) + '</span>' : '')
                        + badge
                        + '</label>';
                });

                $('#sondage-eleves-list').html(html);
                $('#sondage-wrap').show();

                $('#sondage-eleves-list').on('click', '#btn-sondage-check-all', function(){
                    $('#sondage-eleves-list .sp-sondage-eleve-chk').prop('checked', true);
                });
                $('#sondage-eleves-list').on('click', '#btn-sondage-check-none', function(){
                    $('#sondage-eleves-list .sp-sondage-eleve-chk').prop('checked', false);
                });
            });
        },

        sondageQuestionRow: function (idx, type, libelle, obligatoire) {
            libelle     = libelle    || '';
            var checked = obligatoire ? 'checked' : '';
            var noteSel  = type === 'note'  ? 'selected' : '';
            var texteSel = type === 'texte' ? 'selected' : '';
            return '<div class="sp-sondage-q-row" style="display:flex;align-items:center;gap:8px;margin-bottom:6px;background:#f9fafb;border:1px solid #e5e7eb;border-radius:6px;padding:6px 8px;">'
                + '<select class="sp-q-type" style="height:30px;border:1px solid #ccc;border-radius:4px;font-size:12px;">'
                +   '<option value="note"  '  + noteSel  + '>⭐ Note 1-5</option>'
                +   '<option value="texte" ' + texteSel + '>💬 Texte libre</option>'
                + '</select>'
                + '<input type="text" class="sp-q-libelle sp-input" value="' + CAL.esc(libelle) + '" placeholder="Votre question…" style="flex:1;height:30px;font-size:13px;">'
                + '<label style="white-space:nowrap;font-size:12px;">'
                +   '<input type="checkbox" class="sp-q-obligatoire" value="1" ' + checked + ' style="margin-right:3px;">Obligatoire'
                + '</label>'
                + '<button type="button" onclick="this.parentElement.remove();" style="background:none;border:none;cursor:pointer;color:#ef4444;font-size:18px;line-height:1;padding:0 6px;flex-shrink:0;" title="Supprimer cette question">✕</button>'
                + '</div>';
        },

        renderSondageResultats: function (resultats) {
            var $list = $('#sondage-resultats-list').empty();
            // Lien vers page dédiée
            var eventId = CAL.editingEvent ? CAL.editingEvent.id : 0;
            var pageUrl = SpCal.ajaxurl.replace('admin-ajax.php', '') + 'admin.php?page=sp-cal-sondages&event_id=' + eventId;
            $list.append('<p style="margin:0 0 12px;">'
                + '<a href="' + pageUrl + '" target="_blank" class="button button-small">📊 Voir les résultats complets</a>'
                + '</p>');
            if (!resultats || !resultats.length) {
                $list.html('<p style="color:#9ca3af;font-style:italic;">Aucune réponse pour l\'instant.</p>');
                return;
            }
            resultats.forEach(function(res) {
                var q    = res.question;
                var html = '<div style="margin-bottom:14px;padding:10px;background:#fff;border:1px solid #e5e7eb;border-radius:6px;">'
                    + '<strong style="font-size:13px;">' + CAL.esc(q.question) + '</strong>'
                    + ' <em style="font-size:11px;color:#9ca3af;">' + (q.type === 'note' ? 'Note 1-5' : 'Texte libre') + '</em>'
                    + '<br><small style="color:#6b7280;">' + res.nb_reponses + ' réponse(s)</small>';
                if (q.type === 'note' && res.moyenne !== null) {
                    var stars = '';
                    for (var i = 1; i <= 5; i++) { stars += i <= Math.round(res.moyenne) ? '⭐' : '☆'; }
                    html += '<div style="margin-top:6px;">Moyenne : <strong>' + res.moyenne + ' / 5</strong> ' + stars + '</div>';
                } else if (q.type === 'texte' && res.textes && res.textes.length) {
                    html += '<ul style="margin:6px 0 0;padding-left:16px;">';
                    res.textes.forEach(function(t) {
                        html += '<li style="font-style:italic;color:#4b5563;font-size:12px;">"' + CAL.esc(t) + '"</li>';
                    });
                    html += '</ul>';
                } else {
                    html += '<p style="color:#9ca3af;font-style:italic;font-size:12px;">Aucune réponse.</p>';
                }
                html += '</div>';
                $list.append(html);
            });
        },

        saveCompEpreuves: function () {
            if (!CAL.editingEvent) return;
            // Collecter nom + modalite depuis les inputs
            $('#comp-epreuves-list .sp-comp-ep-row').each(function(){
                var idx      = parseInt($(this).data('idx'), 10);
                var nom      = $(this).find('.sp-comp-ep-nom').val().trim();
                var modalite = $(this).find('.sp-comp-ep-modalite').val().trim();
                if (CAL.compEpreuves[idx]) {
                    CAL.compEpreuves[idx].nom      = nom;
                    CAL.compEpreuves[idx].modalite = modalite;
                }
            });
            var payload = CAL.compEpreuves.filter(function(ep){ return ep.nom; })
                .map(function(ep,i){ return {id: ep.id||0, nom: ep.nom, modalite: ep.modalite||'', ordre: i+1}; });
            var btn = $('#btn-save-epreuves').css('opacity','0.5').css('pointer-events','none');
            $.post(SpCal.ajaxurl, {
                action: 'sp_cal_save_comp_epreuves', nonce: SpCal.nonce,
                event_id: CAL.editingEvent.id,
                epreuves: JSON.stringify(payload),
            }, function(res) {
                btn.css('opacity','').css('pointer-events','');
                if (!res.success) { alert('Erreur : '+res.data); return; }
                $('#comp-epreuves-msg').text('✅ Épreuves enregistrées.').show();
                setTimeout(function(){ $('#comp-epreuves-msg').fadeOut(); }, 3000);
                // Recharger pour avoir les IDs
                CAL.loadComp();
            });
        },

        saveCompResultats: function () {
            if (!CAL.editingEvent) return;
            var payload = [];
            var epNames = {};
            CAL.compEpreuves.forEach(function(ep){ epNames[ep.id] = ep.nom; });
            Object.keys(CAL.compResultats).forEach(function(epId){
                Object.keys(CAL.compResultats[epId]).forEach(function(elId){
                    var r = CAL.compResultats[epId][elId];
                    if (!r.medaille && !r.score) return;
                    payload.push({
                        epreuve_id:  parseInt(epId, 10),
                        eleve_id:    parseInt(elId, 10),
                        medaille:    r.medaille || '',
                        score:       r.score    || '',
                        epreuve_nom: epNames[epId] || '',
                    });
                });
            });
            var btn = $('#btn-save-resultats').css('opacity','0.5').css('pointer-events','none');
            $.post(SpCal.ajaxurl, {
                action: 'sp_cal_save_comp_resultats', nonce: SpCal.nonce,
                event_id: CAL.editingEvent.id,
                resultats: JSON.stringify(payload),
            }, function(res) {
                btn.css('opacity','').css('pointer-events','');
                if (!res.success) { alert('Erreur : '+res.data); return; }
                // Redirection vers la page palmarès
                if (res.data && res.data.redirect_url) {
                    $('#comp-resultats-msg').html('✅ Résultats enregistrés. <span style="color:#6b7280;">Redirection vers le palmarès…</span>').show();
                    setTimeout(function(){
                        window.location.href = res.data.redirect_url;
                    }, 1200);
                } else {
                    $('#comp-resultats-msg').text('✅ Résultats enregistrés.').show();
                    setTimeout(function(){ $('#comp-resultats-msg').fadeOut(); }, 3000);
                }
            });
        },

        /* ═══════════════════════════════ DISPONIBILITÉS ENTRAÎNEURS */

        getDispoVal: function (trainer_id, date) {
            var dayDispos = CAL.disposByDate[date] || {};
            var entry     = dayDispos[trainer_id];
            if (!entry) return null;
            return entry.disponible;
        },

        renderDispos: function (date) {
            if (!CAL.trainersList || !CAL.trainersList.length) {
                $('#section-dispos').hide(); return;
            }
            $('#section-dispos').show();
            var dayDispos = CAL.disposByDate[date] || {};
            var html      = '';
            var nb_ok = 0, nb_ko = 0, nb_nr = 0;

            CAL.trainersList.forEach(function(t) {
                var entry      = dayDispos[t.id];
                var dispo      = entry ? entry.disponible : null;
                var note       = entry ? (entry.note || '') : '';
                var nomDisplay = CAL.esc(t.nom_public || t.nom);

                if (dispo === 1)      nb_ok++;
                else if (dispo === 0) nb_ko++;
                else                  nb_nr++;

                // Utilise des <span role="button"> pour éviter les styles WP admin sur <button>
                var btnOk   = '<span class="sp-dispo-act'+(dispo===1?' sp-act-on-ok':'')+'" role="button" tabindex="0" data-trainer-id="'+t.id+'" data-date="'+date+'" data-val="1"   title="Disponible">✅</span>';
                var btnKo   = '<span class="sp-dispo-act'+(dispo===0?' sp-act-on-ko':'')+'" role="button" tabindex="0" data-trainer-id="'+t.id+'" data-date="'+date+'" data-val="0"   title="Indisponible">❌</span>';
                var btnClr  = '<span class="sp-dispo-act sp-dispo-act-clr'+(dispo===null?' sp-act-on-nr':'')+'" role="button" tabindex="0" data-trainer-id="'+t.id+'" data-date="'+date+'" data-val="" title="Effacer">⬜</span>';
                var btnNote = '<span class="sp-dispo-act sp-dispo-act-note" role="button" tabindex="0" data-trainer-id="'+t.id+'" data-date="'+date+'" data-note="'+CAL.esc(note)+'" data-name="'+nomDisplay+'" title="'+(note?'Note : '+CAL.esc(note):'Ajouter une note')+'">✏️</span>';
                // Deux interventions trop éloignées dans la journée → 2 allers-retours (comptés en IK).
                var ar      = entry && entry.allers_retours === 2 ? 2 : 1;
                var btnAr   = dispo === 1 ? '<span class="sp-dispo-act sp-dispo-act-ar'+(ar===2?' sp-act-on-ar':'')+'" role="button" tabindex="0" data-trainer-id="'+t.id+'" data-date="'+date+'" data-ar="'+(ar===2?1:2)+'" title="'+(ar===2?'2 allers-retours ce jour (cliquer pour revenir à 1)':'Passer à 2 allers-retours (interventions trop éloignées)')+'">×2</span>' : '';

                var rowCls = dispo===1 ? 'sp-dispo-row sp-dispo-row-ok' : dispo===0 ? 'sp-dispo-row sp-dispo-row-ko' : 'sp-dispo-row sp-dispo-row-nr';
                html += '<div class="'+rowCls+'" id="dispo-row-'+t.id+'">'
                    +'<span class="sp-dispo-avatar">'+CAL.esc((t.nom_public||t.nom).charAt(0).toUpperCase())+'</span>'
                    +'<span class="sp-dispo-name">'+nomDisplay+'</span>'
                    +(note ? '<span class="sp-dispo-note-badge" title="'+CAL.esc(note)+'">'+CAL.esc(note)+'</span>' : '')
                    +'<span class="sp-dispo-acts">'+btnOk+btnAr+btnKo+btnClr+btnNote+'</span>'
                    +'</div>';
            });

            $('#list-dispos').html(html);

            // Résumé dans le titre
            var sumHtml = '';
            if (nb_ok   > 0) sumHtml += '<span class="sp-dispo-sum-ok">'+nb_ok+'✅</span>';
            if (nb_ko   > 0) sumHtml += '<span class="sp-dispo-sum-ko">'+nb_ko+'❌</span>';
            if (nb_nr   > 0) sumHtml += '<span class="sp-dispo-sum-nr">'+nb_nr+'⬜</span>';
            $('#dispo-summary').html(sumHtml);
        },

        /* ═══════════════════════════════ DOCUMENT UPLOAD */
        uploadDocument: function (evId, file) {
            var fd = new FormData();
            fd.append('action',   'sp_cal_upload_event_doc');
            fd.append('nonce',    SpCal.nonce);
            fd.append('event_id', evId);
            fd.append('document', file);
            $('#doc-upload-progress').show();
            $.ajax({
                url:         SpCal.ajaxurl,
                type:        'POST',
                data:        fd,
                processData: false,
                contentType: false,
                success: function(res) {
                    $('#doc-upload-progress').hide();
                    if (res.success) {
                        if (CAL.editingEvent) { CAL.editingEvent.document_url = res.data.url; CAL.editingEvent.document_nom = res.data.nom; }
                        $('#doc-current-link').attr('href', res.data.url);
                        $('#doc-current-name').text(res.data.nom);
                        $('#doc-current').show();
                        $('#ev-document').val('');
                    } else {
                        alert('Erreur upload : ' + res.data);
                    }
                },
                error: function() { $('#doc-upload-progress').hide(); alert('Erreur réseau lors de l\'upload.'); }
            });
        },

        deleteDocument: function (evId) {
            $.post(SpCal.ajaxurl, {action:'sp_cal_delete_event_doc', nonce:SpCal.nonce, event_id:evId}, function(res){
                if (res.success) {
                    if (CAL.editingEvent) { CAL.editingEvent.document_url = ''; CAL.editingEvent.document_nom = ''; }
                    $('#doc-current').hide();
                    $('#ev-document').val('');
                }
            });
        },

        // allers : 1 ou 2 allers-retours dans la journée ; non précisé = garder la valeur enregistrée.
        // forcer : correction confirmée sur un mois clôturé (IK déjà payées).
        saveDispo: function (trainer_id, date, disponible, note, allers, forcer) {
            var btn = $('.sp-dispo-act[data-trainer-id="'+trainer_id+'"][data-date="'+date+'"]').css('opacity','0.4').css('pointer-events','none');
            $.post(SpCal.ajaxurl, {
                action:     'sp_cal_save_trainer_dispo',
                nonce:      SpCal.nonce,
                trainer_id: trainer_id,
                date:       date,
                disponible: disponible,
                note:       note,
                allers_retours: allers || '', // vide = garder la valeur enregistrée
                confirmer_cloture: forcer ? 1 : '',
            }, function(res) {
                btn.css('opacity','').css('pointer-events','');
                if (!res.success) {
                    // Mois clôturé (IK payées) : correction possible après confirmation, l'écart
                    // apparaîtra en régularisation dans le récapitulatif suivant.
                    if (res.data && res.data.code === 'mois_cloture' && !forcer) {
                        if (confirm(res.data.message + '\n\nModifier quand même ? L\'écart (allers-retours et montant) apparaîtra en régularisation dans le prochain récapitulatif mensuel.')) {
                            CAL.saveDispo(trainer_id, date, disponible, note, allers, true);
                        }
                        return;
                    }
                    alert('Erreur : ' + (res.data && res.data.message ? res.data.message : res.data)); return;
                }

                // Mettre à jour le cache local
                if (!CAL.disposByDate[date]) CAL.disposByDate[date] = {};
                if (disponible === '' || disponible === null) {
                    delete CAL.disposByDate[date][trainer_id];
                } else {
                    CAL.disposByDate[date][trainer_id] = { disponible: parseInt(disponible, 10), note: note, allers_retours: (res.data && res.data.allers_retours) || 1 };
                }

                // Le serveur prévient lui-même le bureau (dates de J à J+3) : simple retour ici.
                if (res.data && res.data.bureau > 0) {
                    $('#dispo-notif-result').text('✉️ Bureau prévenu (' + res.data.bureau + ' destinataire' + (res.data.bureau > 1 ? 's' : '') + ')').show();
                    clearTimeout(CAL.dispoNotifTimer);
                    CAL.dispoNotifTimer = setTimeout(function(){ $('#dispo-notif-result').fadeOut(); }, 4000);
                }

                // Re-render la section dispos + indicateur grille
                CAL.renderDispos(date);
                CAL.refreshDayIndicator(date);
            });
        },

        refreshDayIndicator: function (date) {
            var $cell = $('.sp-cal-day[data-date="'+date+'"]');
            if (!$cell.length) return;
            var dayDispos = CAL.disposByDate[date] || {};
            $cell.find('.sp-dispo-block').remove();
            var trainerHtml = '';
            CAL.trainersList.forEach(function(t){
                var d = dayDispos[t.id];
                // N'afficher que les disponibles
                if (!d || d.disponible !== 1) return;
                var nom = (t.nom_public || t.nom);
                var displayName = nom.length > 12 ? nom.substring(0,11)+'…' : nom;
                var title = nom + (d.allers_retours === 2 ? ' — 2 allers-retours' : '') + (d.note ? ' — ' + d.note : '');
                trainerHtml += '<div class="sp-trainer-row sp-trainer-ok" title="'+CAL.esc(title)+'">'
                    +'<span class="sp-trainer-icon">👤</span>'
                    +'<span class="sp-trainer-name">'+CAL.esc(displayName)+(d.allers_retours === 2 ? ' <b title="2 allers-retours">×2</b>' : '')+'</span>'
                    +(d.note?'<span class="sp-trainer-note-dot" title="'+CAL.esc(d.note)+'">●</span>':'')
                    +'</div>';
            });
            if (trainerHtml) $cell.find('.sp-day-num').after('<div class="sp-dispo-block">'+trainerHtml+'</div>');
        },

        /* ═══════════════════════════════ INSCRIPTIONS — INJECTION CHAMPS */
        /* Peuple les cases à cocher catégories dans la modale inscription */
        populateInscCats: function (data, selectedDisciplines, selectedAges) {
            var wrap = $('#ev-insc-cats-wrap');
            if (!wrap.length) return;

            var discipline = (data && data.discipline) ? data.discipline : (Array.isArray(data) ? data : CAL.catsSaisie);
            var age        = (data && data.age) ? data.age : [];

            if (!discipline.length || !age.length) {
                $.post(SpCal.ajaxurl, { action: 'sp_cal_get_cats_saisie', nonce: SpCal.nonce }, function(res) {
                    if (res.success) {
                        CAL.catsSaisie    = res.data.discipline || [];
                        CAL.catsSaisieAge = res.data.age || [];
                        CAL.populateInscCats(res.data, selectedDisciplines, selectedAges);
                    } else {
                        wrap.html('<span style="font-size:12px;color:#9ca3af;">Aucune cat&eacute;gorie d&eacute;finie</span>');
                    }
                });
                return;
            }

            var html = '';

            if (discipline.length) {
                html += '<div style="width:100%;margin-bottom:4px;"><span style="font-size:11px;font-weight:700;color:#374151;text-transform:uppercase;letter-spacing:.5px;">Discipline</span></div>';
                discipline.forEach(function(cat) {
                    var chk = (!selectedDisciplines || !selectedDisciplines.length || selectedDisciplines.indexOf(cat) !== -1) ? ' checked' : '';
                    html += '<label style="display:flex;align-items:center;gap:4px;background:#fff;border:1px solid #d1d5db;border-radius:5px;padding:3px 8px;cursor:pointer;font-size:12px;border-left:3px solid #0f70b7;">'
                          + '<input type="checkbox" class="sp-insc-disc-cb" value="' + CAL.esc(cat) + '"' + chk + '>'
                          + CAL.esc(CAL.discLabel(cat)) + '</label>';
                });
            }

            if (age.length) {
                html += '<div style="width:100%;margin-top:6px;margin-bottom:4px;"><span style="font-size:11px;font-weight:700;color:#374151;text-transform:uppercase;letter-spacing:.5px;">Tranche d&apos;&acirc;ge</span></div>';
                age.forEach(function(a) {
                    var chk = (!selectedAges || !selectedAges.length || selectedAges.indexOf(a) !== -1) ? ' checked' : '';
                    html += '<label style="display:flex;align-items:center;gap:4px;background:#fff;border:1px solid #d1d5db;border-radius:5px;padding:3px 8px;cursor:pointer;font-size:12px;border-left:3px solid #16a34a;">'
                          + '<input type="checkbox" class="sp-insc-age-cb" value="' + CAL.esc(a) + '"' + chk + '>'
                          + CAL.esc(a) + '</label>';
                });
            }

            if (!html) { html = '<span style="font-size:12px;color:#9ca3af;">Aucune cat&eacute;gorie disponible</span>'; }
            wrap.html(html);
        },

        /* Charge une fois la liste (id, nom) des élèves actifs pour la recherche du ciblage
           manuel — mise en cache dans CAL.elevesPourCiblage (null = pas encore chargé). */
        loadElevesPourCiblage: function () {
            $.post(SpCal.ajaxurl, { action: 'sp_cal_get_eleves_pour_ciblage', nonce: SpCal.nonce }, function(res){
                if (res.success) {
                    CAL.elevesPourCiblage = res.data.eleves || [];
                    CAL.renderExtraChips(); // résout les noms des IDs déjà en attente (ouverture d'un event existant)
                }
            });
        },

        /* Affiche les "chips" (nom + croix pour retirer) des élèves ajoutés manuellement au
           ciblage de l'événement en cours d'édition (CAL.inscExtraIds). */
        renderExtraChips: function () {
            var wrap = $('#ev-insc-extra-chips').empty();
            if (!CAL.elevesPourCiblage) return;
            var byId = {};
            CAL.elevesPourCiblage.forEach(function(el){ byId[el.id] = el.nom; });
            CAL.inscExtraIds.forEach(function(id){
                var nom = byId[id] || ('#' + id);
                wrap.append(
                    '<span style="display:inline-flex;align-items:center;gap:5px;background:#eef2ff;color:#3730a3;border:1px solid #c7d2fe;border-radius:12px;padding:3px 6px 3px 10px;font-size:12px;">'
                    + CAL.esc(nom)
                    + ' <span class="sp-insc-extra-remove" data-id="' + id + '" style="cursor:pointer;font-weight:700;padding:0 4px;">×</span>'
                    + '</span>'
                );
            });
        },

        injectInscriptionFields: function () {
            if ($('#insc-section').length) return; // déjà injecté
            var html = '<div id="insc-section" style="margin-top:14px;padding:12px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;">'
                + '<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">'
                +   '<span style="font-weight:600;font-size:13px;">📋 Inscriptions</span>'
                +   '<a id="insc-voir-link" href="#" target="_blank" style="font-size:12px;color:#0073aa;display:none;">📄 Voir la liste →</a>'
                + '</div>'
                + '<label style="display:flex;align-items:center;gap:8px;font-size:13px;cursor:pointer;margin-bottom:8px;">'
                +   '<input type="checkbox" id="ev-insc-actives"> Activer les inscriptions pour cet événement'
                + '</label>'
                + '<div id="insc-options" style="display:none;padding-top:8px;border-top:1px solid #e2e8f0;margin-top:4px;">'
                +   '<div style="margin-bottom:8px;">'
                +     '<label style="font-size:12px;color:#6b7280;display:block;margin-bottom:3px;">🎯 Public ciblé pour l\'email d\'inscription <span style="font-weight:400;">(aucune case cochée = tous les élèves actifs — sans lien avec le "Groupe / catégorie du cours" ci-dessus)</span></label>'
                +     '<div id="ev-insc-cats-wrap" style="display:flex;flex-wrap:wrap;gap:6px;min-height:26px;margin-bottom:4px;"><span style="font-size:12px;color:#9ca3af;font-style:italic;">Chargement…</span></div>'
                +     '<input type="hidden" id="ev-insc-public" value="">'
                +   '</div>'
                +   '<div style="margin-bottom:10px;">'
                +     '<label style="font-size:12px;color:#6b7280;display:block;margin-bottom:3px;">➕ Ajouter des élèves spécifiques <span style="font-weight:400;">(en plus des cases ci-dessus — pour un cas ponctuel, ex : "tous les combattants" indépendamment de l\'âge)</span></label>'
                +     '<input type="text" id="ev-insc-extra-search" class="sp-input" placeholder="Rechercher un élève par nom…" style="width:100%;height:30px;" autocomplete="off">'
                +     '<div id="ev-insc-extra-results" style="display:none;position:relative;z-index:5;border:1px solid #d1d5db;border-radius:5px;background:#fff;max-height:160px;overflow-y:auto;margin-top:2px;"></div>'
                +     '<div id="ev-insc-extra-chips" style="display:flex;flex-wrap:wrap;gap:6px;margin-top:6px;"></div>'
                +   '</div>'
                +   '<div style="margin-bottom:10px;">'
                +     '<label style="font-size:12px;color:#6b7280;display:block;margin-bottom:3px;">Date limite de réponse <span style="font-weight:400;">(optionnel)</span></label>'
                +     '<input type="date" id="ev-insc-deadline" style="height:30px;border:1px solid #8c8f94;border-radius:4px;padding:0 8px;font-size:13px;">'
                +   '</div>'
                +   '<div style="margin-bottom:4px;">'
                +     '<label style="font-size:12px;color:#6b7280;display:block;margin-bottom:3px;">Message complémentaire <span style="font-weight:400;">(optionnel — inclus dans l\'email d\'invitation)</span></label>'
                +     '<textarea id="ev-insc-message" rows="3" placeholder="Ex : Prévoir repas tiré du sac, tenue de compétition obligatoire…" style="width:100%;border:1px solid #8c8f94;border-radius:4px;padding:6px 8px;font-size:13px;resize:vertical;"></textarea>'
                +   '</div>'
                +   '<div id="insc-send-wrap" style="display:none;padding-top:8px;border-top:1px solid #e2e8f0;">'
                +     '<button type="button" id="insc-send-btn" class="button button-primary" style="margin-right:8px;">📨 Envoyer les invitations</button>'
                +     '<span id="insc-send-result" style="font-size:13px;display:none;"></span>'
                +   '</div>'
                + '</div>'
                + '</div>';
            $('#tab-details').append(html);

            // Toggle options quand on coche/décoche
            $(document).on('change', '#ev-insc-actives', function(){
                var checked = $(this).prop('checked');
                $('#insc-options').toggle(checked);
                if (!checked) {
                    $('#insc-voir-link').hide();
                    $('#insc-send-wrap').hide();
                    $('#insc-send-result').hide();
                }
            });

            // Recherche élèves pour le ciblage manuel ("Ajouter des élèves spécifiques")
            $(document).on('input', '#ev-insc-extra-search', function(){
                var q = $(this).val().trim().toLowerCase();
                var results = $('#ev-insc-extra-results').empty();
                if (!q || !CAL.elevesPourCiblage) { results.hide(); return; }
                var matches = CAL.elevesPourCiblage.filter(function(el){
                    return spTrouve(el.nom, q) && CAL.inscExtraIds.indexOf(el.id) === -1;
                }).slice(0, 8);
                if (!matches.length) { results.hide(); return; }
                matches.forEach(function(el){
                    var row = $('<div></div>')
                        .text(el.nom)
                        .css({ padding:'6px 10px', cursor:'pointer', fontSize:'13px' })
                        .on('mouseenter', function(){ $(this).css('background', '#f3f4f6'); })
                        .on('mouseleave', function(){ $(this).css('background', '#fff'); })
                        .on('mousedown', function(e){ e.preventDefault(); }) // évite le blur avant le click
                        .on('click', function(){
                            CAL.inscExtraIds.push(el.id);
                            CAL.renderExtraChips();
                            $('#ev-insc-extra-search').val('');
                            $('#ev-insc-extra-results').hide().empty();
                        });
                    results.append(row);
                });
                results.show();
            });
            $(document).on('blur', '#ev-insc-extra-search', function(){
                setTimeout(function(){ $('#ev-insc-extra-results').hide(); }, 150);
            });
            $(document).on('click', '.sp-insc-extra-remove', function(){
                var id = parseInt($(this).data('id'), 10);
                CAL.inscExtraIds = CAL.inscExtraIds.filter(function(i){ return i !== id; });
                CAL.renderExtraChips();
            });

            // Bouton envoi invitation depuis la modale
            $(document).on('click', '#insc-send-btn', function(){
                var evId = $(this).data('event-id');
                if (!evId) {
                    $('#insc-send-result').css('color','#b91c1c').text('⚠️ Enregistrez d\'abord l\'événement.').show();
                    return;
                }
                if (!confirm('Envoyer les invitations aux élèves éligibles ?')) return;
                var btn = $(this).prop('disabled', true).text('Envoi…');
                var $res = $('#insc-send-result').hide();
                $.post(SpCal.ajaxurl, {
                    action:   'sp_inscription_envoyer',
                    nonce:    SpCal.nonce,
                    event_id: evId,
                    categories: (function(){
                        var checked = [];
                        $('#ev-insc-cats-wrap .sp-insc-disc-cb:checked').each(function(){ checked.push($(this).val()); });
                        return checked;
                    })(),
                    age_categories: (function(){
                        var checked = [];
                        $('#ev-insc-cats-wrap .sp-insc-age-cb:checked').each(function(){ checked.push($(this).val()); });
                        return checked;
                    })(),
                    extra_eleve_ids: CAL.inscExtraIds
                }, function(res){
                    btn.prop('disabled', false).text('🔁 Renvoyer aux non-répondants');
                    if (res.success) {
                        $res.css('color','#15803d').text('✅ ' + res.data.sent + ' invitation(s) envoyée(s) sur ' + res.data.total + ' élève(s).' + (res.data.en_file > 0 ? ' Envoi étalé : ' + res.data.en_file + ' partiront dans les prochaines minutes.' : '')).show();
                        // Mettre à jour le lien vers la liste
                        var inscUrl = (typeof ajaxurl !== 'undefined' ? ajaxurl.replace('admin-ajax.php','') : '') + 'admin.php?page=sp-cal-inscriptions&event_id=' + evId;
                        $('#insc-voir-link').attr('href', inscUrl).show();
                    } else {
                        $res.css('color','#b91c1c').text('❌ ' + (res.data || 'Erreur')).show();
                        btn.text('📨 Envoyer les invitations');
                    }
                }).fail(function(){
                    btn.prop('disabled', false).text('📨 Envoyer les invitations');
                    $res.css('color','#b91c1c').text('❌ Erreur réseau.').show();
                });
            });
        },

        /* ═══════════════════════════════ UTILITAIRES */
        showView: function (v) {
            $('#modal-view-day').toggle(v==='day');
            $('#modal-view-pick').toggle(v==='pick');
            $('#modal-view-form').toggle(v==='form');
        },
        closeModal: function () {
            $('#sp-event-modal').removeClass('open');
            CAL.editingEvent=null; CAL.presences={}; CAL.notes={}; CAL.elevesAll=[]; CAL.elevesByGroup={}; CAL.catsSaisieAge=[];
            $('#pres-count').hide(); $('#exam-count').hide();
            $('#dispo-notif-result').hide();
        },
        toTimeInput: function (s) {
            if(!s) return '';
            var m;
            if((m=String(s).match(/^(\d{2})h(\d{2})$/))) return m[1]+':'+m[2];
            if((m=String(s).match(/^(\d{2}):(\d{2})/)))  return m[1]+':'+m[2];
            return s;
        },
        intval: function (v) { return parseInt(v, 10) || 0; },
        esc: function (s) {
            return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
        },
        // Libellé lisible d'un code de discipline (TKD/RENFO) — cf. SpCalPro_DB::label_discipline()
        discLabel: function (code) {
            var labels = { TKD: 'Taekwondo', RENFO: 'Renforcement musculaire' };
            return labels[code] || code;
        },
        // Discipline × Pour qui (tranche d'âge) — deux axes fixes remplaçant l'ancien champ texte
        // libre (cf. échange du 18/09/2026). "Autre" couvre les sorties/fêtes qui ne relèvent pas
        // de l'objet sportif du club.
        COURS_DISCIPLINES: ['Taekwondo', 'Renforcement musculaire', 'Autre'],
        COURS_AGES:        ['Baby', 'Enfant', 'Ado/adulte', 'Tout âge'],

        renderCoursCategorieWrap: function (selectedDiscipline, selectedAge, categorie) {
            var html = '';

            html += '<div style="width:100%;margin-bottom:4px;"><span style="font-size:11px;font-weight:700;color:#374151;text-transform:uppercase;letter-spacing:.5px;">Discipline</span></div>';
            CAL.COURS_DISCIPLINES.forEach(function(d) {
                var chk = (selectedDiscipline.indexOf(d) !== -1) ? ' checked' : '';
                html += '<label style="display:flex;align-items:center;gap:4px;background:#fff;border:1px solid #d1d5db;border-radius:5px;padding:3px 8px;cursor:pointer;font-size:12px;border-left:3px solid #0f70b7;">'
                      + '<input type="checkbox" class="sp-ev-disc-cb" value="' + CAL.esc(d) + '"' + chk + '>'
                      + CAL.esc(d) + '</label>';
            });

            html += '<div style="width:100%;margin-top:6px;margin-bottom:4px;"><span style="font-size:11px;font-weight:700;color:#374151;text-transform:uppercase;letter-spacing:.5px;">Pour qui</span></div>';
            CAL.COURS_AGES.forEach(function(a) {
                var chk = (selectedAge.indexOf(a) !== -1) ? ' checked' : '';
                html += '<label style="display:flex;align-items:center;gap:4px;background:#fff;border:1px solid #d1d5db;border-radius:5px;padding:3px 8px;cursor:pointer;font-size:12px;border-left:3px solid #16a34a;">'
                      + '<input type="checkbox" class="sp-ev-age-cb" value="' + CAL.esc(a) + '"' + chk + '>'
                      + CAL.esc(a) + '</label>';
            });

            // Cours spécial (liste de Paramètres > Cours & couleurs) : il a sa propre couleur. Un cours
            // enregistré avec un cours spécial porte son nom dans « categorie ».
            var speciaux = SpCal.coursSpeciaux || [];
            if (speciaux.length) {
                html += '<div style="width:100%;margin-top:6px;margin-bottom:4px;"><span style="font-size:11px;font-weight:700;color:#374151;text-transform:uppercase;letter-spacing:.5px;">Cours spécial</span></div>'
                      + '<select id="ev-cours-special" class="sp-input" style="max-width:100%;"><option value="">— Aucun (cours habituel) —</option>';
                speciaux.forEach(function(s) {
                    html += '<option value="' + CAL.esc(s) + '"' + (s === categorie ? ' selected' : '') + '>' + CAL.esc(s) + '</option>';
                });
                html += '</select>';
            }

            $('#ev-categorie-wrap').html(html);
        },
    };

    $(document).ready(function(){
        if($('#sp-cal-container').length) CAL.init();
    });

}(jQuery));
