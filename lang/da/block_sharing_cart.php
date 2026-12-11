<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Danish language strings for the Sharing Cart block.
 *
 * @package   block_sharing_cart
 * @copyright moxis
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

$string['anonymize_user_data'] = 'Vil du anonymisere brugerdata?';
$string['as_new_section_after'] = 'som en ny sektion efter';
$string['atleast_one_course_module_must_be_included'] = 'Mindst et kursusmodul skal inkluderes,' .
    ' vælg venligst mindst et kursusmodul at inkludere.';
$string['backup_a_section'] = 'Kopier en sektion';
$string['backup_failed'] = 'Backuppen mislykkedes. Du kan slette elementet fra Delingskurven og prøve igen.';
$string['backup_item'] = 'Kopiér element';
$string['backup_settings'] = 'Kopieringsindstillinger';
$string['backup_without_user_data'] = 'Kopiér uden brugerdata.';
$string['basket_icons_notice'] = 'Delingskurvens kurvikoner vises ikke længere som standard.' .
    ' Fra Moodle 6.0 bliver Delingskurvens kurvikoner udfaset.' .
    ' Træk en aktivitet eller sektion ind i Delingskurven for at tilføje den.' .
    ' Indtil da kan en administrator slå ikonerne til igen under indstillingerne for Delingskurv.';
$string['bulk_delete'] = 'Slet flere';
$string['cachedef_restore_outcomes'] = 'Seneste gendannelsesresultater fra Delingskurven';
$string['cachedef_section_names'] = 'Sikkerhedskopierede sektionstitler';
$string['cancel_bulk_delete'] = 'Annuller';
$string['confirm_copy_item'] = 'Er du sikker på, at du vil kopiere denne backup?';
$string['confirm_copy_item_form_text'] = 'Er du sikker på, at du vil kopiere denne backup? Nedenfor kan du vælge,' .
    ' hvad der skal inkluderes i kopien.';
$string['confirm_delete_item'] = 'Er du sikker på, at du vil slette denne backup? Alle under-elementer vil også blive slettet.';
$string['confirm_delete_items'] = 'Er du sikker på, at du vil slette disse backups? Alle under-elementer vil også blive slettet.';
$string['copy'] = 'Kopiér';
$string['copy_here'] = 'Kopiér hertil';
$string['copy_into_destination'] = 'Kopiér til {$a}';
$string['copy_item'] = 'Kopier backup';
$string['copy_new_section'] = 'Kopiér som en ny sektion i {$a}';
$string['copy_quiz_warning'] = 'Advarsel! - Du er ved at kopiere en quiz til Delingskurven. Dette kan tage et stykke tid,' .
    ' hvis der er mange spørgsmål i kurset.';
$string['copy_section'] = 'Kopiér sektion';
$string['copy_this_course'] = 'Kopier dette kursus';
$string['copy_to_course'] = 'Kopiér til kurset';
$string['copy_to_sharing_cart'] = 'Kopiér til Delingskurven';
$string['copy_user_data'] = 'Vil du inkludere brugerdata? (f.eks. ordbog/wiki/database indlæg)';
$string['copying_this_item'] = 'Kopierer denne backup';
$string['delete_item'] = 'Slet backup';
$string['delete_items'] = 'Slet backups';
$string['delete_marked_items'] = 'Slet valgte elementer';
$string['deselect_all'] = 'Fravælg alle';
$string['dismiss_basket_icons_notice'] = 'Skjul denne besked';
$string['dismiss_basket_icons_notice_failed'] = 'Beskeden kunne ikke skjules. Prøv igen.';
$string['drop_here'] = 'Slip en aktivitet eller sektion her for at føje den til din delingskurv.';
$string['empty_section_restore'] = 'Noget gik galt i forsøget på at kopiere det valgte fra sharing cart. Det valgte emne er tomt.';
$string['has_items'] = 'Klik på <i class="fa fa-clone"></i> ikonet for at kopiere elementer fra Delingskurven til kurset.';
$string['has_items_drag'] = 'Træk elementer fra Delingskurven hen til det sted i kurset, hvor de skal kopieres til.';
$string['import_subsection_into_default_named_section_warning'] = 'Du er ved at kopiere en delsektion ind til en sektion' .
    ' uden et navn. Dette vil overskrive navnet på sektionen.';
$string['into_section'] = 'ind i sektion';
$string['into_sharing_cart'] = 'ind i delingskurv';
$string['items'] = 'Backups';
$string['legacy_section_info'] = 'Dette er en gammel sektion. Delingskurven kan ikke kopiere denne sektion,' .
    ' men de enkelte aktiviteter er stadig tilgængelige.';
$string['maybe_the_queue_is_stuck'] = 'Hvis du vil køre kopieringen nu, skal du klikke på knappen ovenfor.';
$string['module_is_disabled_on_site'] = 'Dette modul er blevet deaktiveret på siden, og du vil ikke kunne kopiere det.';
$string['no_course_modules_in_section'] = 'Ingen kursusmoduler i denne sektion';
$string['no_course_modules_in_section_description'] = 'Denne sektion indeholder ikke nogen kursusmoduler,' .
    ' og du kan derfor ikke kopiere den.';
$string['no_items'] = 'Ingen backups.<br><br>Træk og slip aktiviteter eller sektioner ind i Delingskurven for at tilføje dem.';
$string['no_restores'] = '<div class="no-restores fst-italic text-muted">Ingen kopieringer i kø.</div>';
$string['nopermissions'] = 'Du har ikke tilladelse til at lave backup eller gendanne elementer i dette kursus.' .
    ' Kontakt venligst din administrator, hvis du mener, dette er en fejl.';
$string['old_version_module_info'] = 'Dette element blev backup\'et med en tidligere version.';
$string['old_version_section_info'] = 'Denne sektion blev backup\'et med en tidligere version.';
$string['original_course'] = 'Originalt kursus:';
$string['pluginname'] = 'Delingskurv';
$string['privacy:erasurepending'] = 'Din delingskurv er ikke tilgængelig, mens persondata slettes. Prøv igen senere.';
$string['privacy:metadata:core_files'] = 'Delingskurven gemmer sikkerhedskopier i kurvejerens brugerkontekst.' .
    ' Sikkerhedskopier eksporteres ikke ved anmodninger om persondata, da de kan indeholde data om andre brugere.';
$string['privacy:metadata:erasure:contextid'] = 'ID for den oprindelige brugerkontekst.';
$string['privacy:metadata:erasure:summary'] = 'Afventende anmodninger om sletning af persondata.';
$string['privacy:metadata:erasure:userid'] = 'Ejeren, hvis data i Delingskurven slettes.';
$string['privacy:metadata:pending_restores:customdata'] =
    'Opgavens data indeholder et øjebliksbillede af elementet i delingskurven' .
    ' og indstillingerne for sikkerhedskopiering eller gendannelse.' .
    ' Eksporten indeholder kun opgave-ID, destinationskursus-ID, element-ID, navn, type og planlagt tidspunkt.' .
    ' En genforsøgt sletning indeholder brugerens ID og den oprindelige konteksts ID.';
$string['privacy:metadata:pending_restores:scheduled_time'] = 'Hvornår Moodle er planlagt til at køre opgaven.';
$string['privacy:metadata:pending_restores:summary'] = 'Afventende sikkerhedskopieringer og gendannelser fra Delingskurven gemmes som asynkrone' .
    ' Moodle-opgaver.' .
    ' Identificerende metadata medtages i eksporten, men ikke de rå opgavedata.' .
    ' Genforsøg på sletning gemmes også som opgaver, indtil oprydningen lykkes.';
$string['privacy:metadata:pending_restores:task_id'] = 'ID for Moodles asynkrone opgave.';
$string['privacy:metadata:pending_restores:user_id'] = 'ID for brugeren, der anmodede om sikkerhedskopieringen eller gendannelsen.';
$string['privacy:metadata:preference:block_sharing_cart_basket_notice_dismissed'] =
    'Om brugeren har afvist beskeden om skjulte kurvikoner i Delingskurven.';
$string['privacy:metadata:restore_outcomes:copy_state'] = 'Hvor langt Moodle nåede med at kopiere elementet.';
$string['privacy:metadata:restore_outcomes:course_id'] = 'ID for destinationskurset.';
$string['privacy:metadata:restore_outcomes:name'] = 'Elementets navn, som vises ved en mislykket kopiering.';
$string['privacy:metadata:restore_outcomes:refresh_course'] = 'Om destinationskurset skal opdateres.';
$string['privacy:metadata:restore_outcomes:succeeded'] = 'Om kopieringen blev gennemført.';
$string['privacy:metadata:restore_outcomes:summary'] = 'Seneste kopieringsresultater gemmes i en brugerspecifik cache i op til' .
    ' 24 timer, højst 50 resultater pr. destinationskursus.';
$string['privacy:metadata:restore_outcomes:task_id'] = 'ID for Moodles asynkrone opgave.';
$string['privacy:metadata:restore_outcomes:time'] = 'Hvornår kopieringsresultatet blev registreret.';
$string['privacy:metadata:restore_outcomes:to_section_id'] = 'ID for destinationssektionen.';
$string['privacy:metadata:sharing_cart_items:file_id'] = 'Fil-ID\'et for backuppen';
$string['privacy:metadata:sharing_cart_items:name'] = 'Navnet på elementet';
$string['privacy:metadata:sharing_cart_items:old_instance_id'] = 'Det gamle instans-ID for elementet';
$string['privacy:metadata:sharing_cart_items:original_course_fullname'] = 'Det fulde navn på det originale kursus';
$string['privacy:metadata:sharing_cart_items:parent_item_id'] = 'Forældre elementets ID for elementet';
$string['privacy:metadata:sharing_cart_items:sortorder'] = 'Sorteringsrækkefølgen for elementet';
$string['privacy:metadata:sharing_cart_items:status'] = 'Status for elementet';
$string['privacy:metadata:sharing_cart_items:tabledesc'] = 'Tabellen, der gemmer delingskurv elementer';
$string['privacy:metadata:sharing_cart_items:timecreated'] = 'Tidspunktet for oprettelsen af elementet';
$string['privacy:metadata:sharing_cart_items:timemodified'] = 'Tidspunktet for ændringen af elementet';
$string['privacy:metadata:sharing_cart_items:type'] = 'Typen af elementet';
$string['privacy:metadata:sharing_cart_items:user_id'] = 'Bruger-ID\'et, som elementet tilhører';
$string['privacy:preference:block_sharing_cart_basket_notice_dismissed'] =
    'Om du har afvist beskeden om skjulte kurvikoner i Delingskurven.';
$string['rename_item'] = 'Omdøb backup';
$string['restore_destination_unavailable'] = 'Elementet eller destinationen er ikke længere tilgængelig. Genindlæs siden og prøv igen.';
$string['restore_failed'] = 'Gendannelsen mislykkedes (task id: {$a}). Denne besked vil forsvinde efter et stykke tid.';
$string['restore_failure_notice'] = 'Kunne ikke kopiere ”{$a}” til dette kursus. Prøv igen, eller kontakt din administrator, hvis problemet fortsætter.';
$string['restore_post_copy_warning'] = '”{$a}” blev kopieret, men nogle afsluttende trin mislykkedes. Kontrollér destinationen, før du kopierer igen. Kontakt din administrator, hvis noget mangler eller ligger forkert.';
$string['restore_refresh_failed'] = 'Kursusvisningen kunne ikke opdateres. Genindlæs siden for at kontrollere destinationen, før du kopierer igen.';
$string['restore_selected_item_in_section'] = 'Dette element bliver gendannet i {$a}, fordi dets overordnede sektion ikke er valgt.';
$string['restore_uncertain_warning'] = 'Kopieringen af ”{$a}” blev ikke fuldført. Noget indhold kan allerede være i kurset. Kontrollér destinationen, før du kopierer igen.';
$string['restores'] = 'Kopieringer i kø';
$string['run_now'] = 'Kør nu';
$string['select_all'] = 'Vælg alle';
$string['settings:enable_drop_zones'] = 'Aktivér slipzoner';
$string['settings:enable_drop_zones_desc'] = 'Vis kopiér-ikonet på elementer i Delingskurven, som markerer slipzoner i kurset' .
    ' man kan klikke på. Elementer kan altid trækkes direkte hen til en placering i kurset; slå dette fra for kun at tilbyde det.' .
    ' På touchskærme forbliver kopiér-ikonet tilgængeligt. Bemærk at slipzonerne også er måden at kopiere på med tastaturet.';
$string['settings:show_copies_queued_segment_when_empty'] = 'Vis "Kopieringer i kø" segment, når det er tomt.';
$string['settings:show_copies_queued_segment_when_empty_desc'] = 'Vis "Kopieringer i kø" segmentet i Delingskurven, ' .
    ' selv når der ikke er nogen kopieringer i kø.';
$string['settings:show_copy_section_in_block'] = 'Vis "Kopiér sektion" knap i blokken';
$string['settings:show_copy_section_in_block_desc'] = 'Vis "Kopiér sektion" knap i Delingskurv blokken. Hvis du skjuler knappen,' .
    ' kan brugerne stadig kopiere sektioner ved at trække og slippe dem ind i Delingskurven.';
$string['settings:show_sharing_cart_basket'] = 'Vis delingskurv kurv';
$string['settings:show_sharing_cart_basket_desc'] = 'Vis delingskurvens kurvikoner ved aktiviteter og sektioner,' .
    ' når kurset er i redigeringstilstand.' .
    ' Brugerne kan klikke på et ikon for at kopiere indhold til Delingskurven.' .
    ' Ikonerne er som standard skjult;' .
    ' aktiviteter og sektioner kan stadig trækkes og slippes i kurven.';
$string['sharing_cart:addinstance'] = 'Tilføj en ny Delingskurv blok';
$string['sharing_cart:manual_run_task'] = 'Kør kopiering opgaver manuelt';
$string['task:privacy_erasure'] = 'Genforsøg sletning af persondata i Delingskurven';
$string['you_do_not_have_permission_to_configure_restores'] = 'Du har ikke tilladelse til at konfigurere gendannelser.' .
    ' Kontakt venligst din administrator, hvis du mener, dette er en fejl.';
$string['you_may_need_to_reload_the_course_warning'] = 'Element(er) indsat. Du skal muligvis genindlæse kursussiden' .
    ' for at se ændringerne afspejlet korrekt.';
