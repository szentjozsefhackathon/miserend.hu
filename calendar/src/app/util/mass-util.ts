import {EventInput} from '@fullcalendar/core';
import {DateTime} from 'luxon';
import {Renum} from '../enum/recurrence';
import {DateTimeUtil} from './date-time-util';
import {Mass} from '../model/mass';
import {Rite, RITE_DEFINITIONS} from '../enum/rites';
import {LanguageCode} from '../enum/language-code';
import {CalendarEvent} from '../model/calendar/calendar-event';
import {RecurrenceRule} from '../model/calendar/recurrence-rule';
import {Church, ChurchFamilyMember} from '../model/church';
import {DialogEvent} from '../model/dialog-event';
import {GeneratedPeriod} from '../model/generated-period';
import {ScriptUtil} from './script-util';
import {TranslateService} from '@ngx-translate/core';
import {ChristmasDay} from "../enum/christmas-day";
import {EasterDay} from "../enum/easter-day";
import {Day} from "../enum/day";
import {SpecialType} from "../model/period";
import {MassTitleCategory} from '../enum/mass-categories';
import {MassTitleCategoryConfig} from './mass-title-category-config';
import {MASS_DEFINITIONS_DATA, MassDefinitionsHelper} from '../data/mass-definitions';

export class MassUtil {

  private static tmpEventIdCounter: number = -1;

  /*
   * #957: az 53. hét páratlan. A „páratlan hét" az ISO-hétszám paritása (a szerver így
   * számol), és az 53 páratlan. A 2026-os ISO-évnek 53 hete van (dec. 28. – 2027. jan. 3.);
   * a lista eddig 51-gyel zárult, ezért a kereső, az API és az iCal ezen a héten egyetlen
   * páros vagy páratlan heti alkalmat sem adott. Az 53. és az 1. hét így egymás után
   * páratlan. ISO-ban 52 hetes évben nincs 53. hét. A naptár rrule.js-e viszont vasárnap
   * kezdődő hetekkel számol (`firstDay: 7`, WKST=SU), és évhatár körüli napokat néha
   * 53-nak vesz (pl. 2027. jan. 1–2.); ott a páratlan alkalom jelenik meg.
   */
  private static readonly oddWeeks: number[] = [1,3,5,7,9,11,13,15,17,19,21,23,25,27,29,31,33,35,37,39,41,43,45,47,49,51,53];
  private static readonly evenWeeks: number[] = [2,4,6,8,10,12,14,16,18,20,22,24,26,28,30,32,34,36,38,40,42,44,46,48,50,52];

  public static createSimpleCalendarEventByDate(date: Date, churchRite: Rite, massId: number, translate: TranslateService): CalendarEvent {
    return {
      title: translate.instant(this.getSimpleTitleByRite(churchRite)),
      rrule: {
        dtstart: DateTimeUtil.getIsoString(date),
        freq: 'daily',
        count: 1,
      },
      extendedProps: {
        massId: massId
      }
    };
  }

  public static createSimpleMassByDate(date: Date, church: Church, massId: number, translate: TranslateService): Mass {
    return {
      id: massId,
      churchId: church.id,
      title: translate.instant(this.getSimpleTitleByRite(church.rite)),
      rite: church.rite,
      startDate: DateTimeUtil.getIsoString(date),
      lang: LanguageCode.HU
    };
  }

  public static createMass(calendarEvent: CalendarEvent, dialogEvent: DialogEvent, church: Church, massId: number): Mass {
    return {
      /*
       * Meglévő misénél a kiüríthető mezők akkor is mennek, ha üresek: kifejezett null-lal.
       * A szerver csak a kapott kulcsokat írja, hiányzó kulccsal a régi érték maradna (az
       * utolsó kivett alkalom, a régi helyszín, a 2 órás hossz, a kézi kizárás). Ha van
       * értékük, a lenti sorok felülírják. A null hossz az alapértelmezett 1 óra, ahogy új
       * misénél is. Új misénél (negatív azonosító) a hiányzó kulcs is NULL, ott nem kell.
       */
      ...(massId > 0 && {
        duration: null,
        exdate: null,
        manualExperiod: null,
        locationLat: null,
        locationLon: null,
        locationName: null,
      }),
      id: massId,
      churchId: church.id,
      ...(dialogEvent.period?.periodId && {periodId: dialogEvent.period?.periodId}),
      title: calendarEvent.title,
      ...(dialogEvent.types && {types: dialogEvent.types}),
      rite: dialogEvent.rite,
      startDate: calendarEvent.rrule.dtstart,
      ...(calendarEvent.duration && {duration: calendarEvent.duration}),
      ...(calendarEvent.rrule && {rrule: calendarEvent.rrule}),
      ...(calendarEvent.exdate && {exdate: calendarEvent.exdate}),
      // #428: a felhasználó által manuálisan kiválasztott "kivétel időszakok" a
      // KÜLÖN `manualExperiod` mezőbe kerülnek – NEM az `experiod`-ba. Így sem a
      // backend `optimizeExperiods`, sem a frontend collision-logika nem törli ki
      // őket akkor sem, ha a kizárt periódusban egyáltalán nincs is külön mise.
      // Az auto `experiod`-ot ezután az exclude*PeriodMasses* helper-ek építik fel.
      ...(dialogEvent.manualExperiod && dialogEvent.manualExperiod.length > 0 && {manualExperiod: [...dialogEvent.manualExperiod]}),
      lang: MassUtil.languageCodesToLang(dialogEvent.language),
      comment: dialogEvent.comment,
      // #431: az alkalom saját helyszíne. Csak akkor küldjük, ha MINDKÉT koordináta
      // megvan — fél koordinátával nem lehet térképre tenni, és a féligkész adat
      // rosszabb, mint a hiányzó.
      ...(dialogEvent.locationLat != null && dialogEvent.locationLon != null && {
        locationLat: dialogEvent.locationLat,
        locationLon: dialogEvent.locationLon,
        locationName: dialogEvent.locationName ?? null,
      }),
      /*
       * #921: a celebráns nevét csak akkor küldjük, ha a dialógus megkapta. A kiürített
       * mező KIFEJEZETT null — enélkül a szerver nyers UPDATE-je a régi nevet hagyná a
       * helyén (a helyszínnél épp ez a minta: ott a hiányzó kulcs nem töröl).
       * Ha a mise nem hozta a kulcsot, mi sem küldjük: így nincs fantom-javaslat (#352).
       */
      ...(dialogEvent.celebrant !== undefined && {celebrant: MassUtil.normalizeCelebrant(dialogEvent.celebrant)}),
    };
  }

  /** #921: a `cal_masses.celebrant` oszlop hossza. */
  public static readonly CELEBRANT_MAX_LENGTH = 100;

  /**
   * #921: a celebráns nevének tisztítása — egy sorba, vágva, az üres érték `null`.
   *
   * A szerver ugyanezt teszi (`CalMass::normalizeCelebrant`), ugyanazzal a
   * karakterosztállyal és karakterre (nem UTF-16 egységre) vágva. Ha a kettő eltérne,
   * egy már tárolt nevet a kliens „megváltozottnak" látna, és fantom-javaslat lenne
   * belőle (#352).
   */
  public static normalizeCelebrant(value: string | null | undefined): string | null {
    if (typeof value !== 'string') {
      return null;
    }
    const nev = value.replace(/[\p{C}\p{Z}\s]+/gu, ' ').trim();
    if (nev === '') {
      return null;
    }
    return Array.from(nev).slice(0, MassUtil.CELEBRANT_MAX_LENGTH).join('').trim();
  }

  /** #921: a misék celebránsai, ismétlés nélkül, magyar ábécérendben (a szűrőhöz). */
  public static celebrantsOf(masses: Iterable<Mass>): string[] {
    const nevek = new Set<string>();
    for (const mass of masses) {
      const nev = MassUtil.normalizeCelebrant(mass.celebrant);
      if (nev !== null) {
        nevek.add(nev);
      }
    }
    return [...nevek].sort((a, b) => a.localeCompare(b, 'hu'));
  }

  /** #921: a szűrő engedi-e az eseményt. Szűrő nélkül (`null`) minden látszik. */
  public static matchesCelebrant(celebrant: string | null | undefined, filter: string | null | undefined): boolean {
    if (filter == null || filter === '') {
      return true;
    }
    return MassUtil.normalizeCelebrant(celebrant) === filter;
  }

  /**
   * #428: A ténylegesen kizárandó időszakok azonosítói – az automatikusan
   * számolt `experiod` (ütközés-elkerülés) ÉS a felhasználó által kézzel
   * beállított `manualExperiod` uniója. Egy mise sosem zárja ki a saját
   * időszakát. Ezt használjuk mindenhol, ahol a kizárás ténylegesen rejt
   * (naptár exrule, mise-lista, összefoglaló) – a két tömb külön él a state-ben.
   */
  public static getEffectiveExperiod(mass: Mass): number[] {
    const merged = new Set<number>([
      ...(mass.experiod ?? []),
      ...(mass.manualExperiod ?? []),
    ]);
    if (mass.periodId != null) {
      merged.delete(mass.periodId);
    }
    return [...merged];
  }

  public static createCalendarEvent(mass: Mass, periods: GeneratedPeriod[], recentExDates?:string[], translate?: TranslateService): CalendarEvent[] {
    const calEvents: CalendarEvent[] = [];
    // #428: az auto + kézi kizárt időszakok uniója rejt a naptárban.
    const effectiveExperiod = MassUtil.getEffectiveExperiod(mass);
    //ha rendes ismétlődő esemény
    if (mass.rrule && mass.periodId) {
      periods
        .filter(gp => mass.periodId != null ? gp.periodId === mass.periodId: true)
        .forEach(period => {
        const calEvent: CalendarEvent = {
          //id: mass.id!.toString(),
          title: mass.title,
          rrule: MassUtil.calendarRRule(mass.rrule!),
          ...(mass.duration && {duration: mass.duration}),
          ...(mass.exdate && {exdate: mass.exdate}),
          ...(effectiveExperiod.length > 0 && {exrule: MassUtil.generateExRule(mass.rrule!, effectiveExperiod, periods)}),
          extendedProps: {
            massId: mass.id,
            recentExDates: recentExDates?.map(date=>date.slice(0, 10)),
            massTitleCategory: MassUtil.getCategoryByTitle(mass.title, translate)
          },
          color:period.color
        };
        calEvent.rrule!.dtstart = period.startDate + mass.rrule!.dtstart.substring(10);
        if (mass.rrule!.until) {
          calEvent.rrule!.until = period.endDate;
        }
        // #979: az éves szabály napja az időszak kezdőnapja, a hét napját és a bysetpos-t a
        // szerver (SimpleRRule) nem nézi. A januári átállás az újévi misékre a 2026-os napot is
        // elmentette (`byweekday: ['TH']`), az rrule.js pedig ezt szűrőnek veszi: a mise csak
        // abban az évben látszott, amikor jan. 1. csütörtök.
        if (calEvent.rrule!.freq === 'yearly') {
          delete calEvent.rrule!.byweekday;
          delete calEvent.rrule!.bysetpos;
        }
          calEvents.push(calEvent);
      });
    
    // Ha van ismétlődés, de nincs hozzárendelve periódus.
    // Ez akkor fordulhat elő, ha importálunk külső naptárból. Mert a felületenilyet nem lehet beállítani
    } else if (mass.rrule ) {
      
      const calEvent: CalendarEvent = {
        //id: mass.id!.toString(),
        title: mass.title,
        rrule: MassUtil.calendarRRule(mass.rrule!),
        ...(mass.duration && {duration: mass.duration}),
        ...(mass.exdate && {exdate: mass.exdate}),
        ...(effectiveExperiod.length > 0 && {exrule: MassUtil.generateExRule(mass.rrule!, effectiveExperiod, periods)}),
        extendedProps: {
          massId: mass.id,
          recentExDates: recentExDates?.map(date=>date.slice(0, 10)),
          massTitleCategory: MassUtil.getCategoryByTitle(mass.title, translate)
        }
        
      };
      console.log(calEvent);            
      calEvents.push(calEvent);
      
      
    } else {
      const calEvent: CalendarEvent = {
         title: mass.title,
         rrule: {
           dtstart: mass.startDate,
           freq: 'daily',
           count: 1,
         },
         exdate: [],
         exrule: [],
         extendedProps: {
           massId: mass.id,
           recentExDates: recentExDates?.map(date=>date.slice(0, 10)),
           massTitleCategory: MassUtil.getCategoryByTitle(mass.title, translate)
         },
       };
      calEvents.push(calEvent);
    }
    return calEvents;
  }

  /**
   * #979: a tárolt szabály másolata a naptárnak, hétfői hétkezdettel (WKST=MO).
   *
   * Ha a szabály nem mondja meg, a FullCalendar rrule-pluginja a naptár `firstDay`-éből
   * számolja a hét kezdetét. Nálunk ez vasárnap (`firstDay: 7`), így a naptár a hetet
   * vasárnaptól számozta, a szerver, az iCal és az app pedig ISO-hét szerint, hétfőtől.
   * A páros és páratlan heti alkalmak emiatt a naptárban a szomszédos hétre kerültek:
   * 2026-ban a hétköznapiak, 2025-ben és 2027-ben a vasárnapiak. A WKST csak a hétszámos
   * (`byweekno`) és a több hetente ismétlődő szabályt érinti.
   *
   * A mentett szabályba nem kerül bele: ez csak a megjelenítésnek szól.
   */
  private static calendarRRule(rrule: RecurrenceRule): RecurrenceRule {
    return {...ScriptUtil.clone(rrule), wkst: Day.MO};
  }

  /**
   * #506: `otherChurchNames` a rokon templomok neve — család módban ebből derül ki a
   * naptárban, melyik esemény melyik templomé.
   *
   * A saját templom miséin SEMMI nem változik: a térkép csak a rokon templomokat
   * tartalmazza, tehát az egy-templomos szerkesztő ugyanazt a címet mutatja, mint eddig.
   */
  public static createCalendarEvents(masses: Mass[], periods: GeneratedPeriod[], changes: number[], deletedMasses: number[], deletedDates:Map<number, string[]>, translate?: TranslateService, otherChurchNames?: Map<number, string>): CalendarEvent[] {
    const calEvents: CalendarEvent[] = [];
    masses.forEach(mass   => {
      const calendarEvents = this.createCalendarEvent(mass, periods, deletedDates.get(mass.id), translate );

      const otherChurch = otherChurchNames?.get(mass.churchId);
      if (otherChurch) {
        calendarEvents.forEach(event => {
          event.title = otherChurch + ' — ' + event.title;
          event.extendedProps = { ...(event.extendedProps ?? {}), churchId: mass.churchId, churchName: otherChurch };
        });
      }

      // #921: ki tartja — a szűrő és a listás nézet innen olvassa.
      const celebrant = MassUtil.normalizeCelebrant(mass.celebrant);
      if (celebrant !== null) {
        calendarEvents.forEach(event => {
          event.extendedProps = { ...(event.extendedProps ?? {}), celebrant };
        });
      }

      if(mass.id < 0){
        calendarEvents.forEach(event =>{
          event.color = "#32CD32FF"
        })
      }
      else if (changes.includes(mass.id)){
        calendarEvents.forEach(event =>{
          event.color = "#ADFF2FFF"
        })
      }
      else if(deletedMasses.includes(mass.id)){
        calendarEvents.forEach(event =>{
          event.color = "#FF0000FF"
        })
      }
      calEvents.push(...calendarEvents);
    });
    return calEvents;
  }

  /**
   * Események a szerver időpontjaival. A cím, a szín és a hossz a szabályból készült eseményé,
   * a napokat a szerver mondja meg.
   */
  public static createEventsFromStarts(ruleEvents: CalendarEvent[], starts: Record<string, string[]>): EventInput[] {
    // Egy misének időszak-példányonként külön eseménye van, mintának az első elég.
    const templates = new Map<number, CalendarEvent>();
    for (const event of ruleEvents) {
      const massId = event.extendedProps.massId!;
      if (!templates.has(massId)) {
        templates.set(massId, event);
      }
    }

    return [...templates].flatMap(([massId, {title, color, duration, extendedProps}]) =>
      (starts[massId] ?? []).map(start => ({
        title, color, extendedProps, start,
        ...(duration && {end: DateTime.fromISO(start).plus(duration).toFormat("yyyy-MM-dd'T'HH:mm")}),
      })));
  }

  public static createEventByPeriods(event: CalendarEvent, periods: GeneratedPeriod[]): CalendarEvent[] {
    const events: CalendarEvent[] = [];
    for (const period of periods) {
      const calEvent = ScriptUtil.clone(event);
      calEvent.rrule.dtstart = period.startDate + calEvent.rrule.dtstart.substring(10);
      if (calEvent.rrule.until) {
        calEvent.rrule.until = period.endDate;
      }
      events.push(calEvent);
    }
    return events;
  }

  public static createEventByType(event: DialogEvent, massId: number, specialPeriodType?: SpecialType | null, translate?: TranslateService): CalendarEvent {
    const dtstart: string = DateTimeUtil.getIsoString(event.start, event.period?.startDate);
    const periodEnd = event.period?.endDate;

    let rrule: RecurrenceRule;

    if (specialPeriodType === SpecialType.CHRISTMAS) {
      rrule = {
        dtstart: dtstart,
        until: periodEnd,
        freq: 'monthly',
        bymonth: 12,
        bymonthday: [this.getWeekdayByChristmasDay(event.selectedChristmasDay!)],
      };
    } else if (specialPeriodType === SpecialType.EASTER) {
      rrule = {
        dtstart: dtstart,
        until: periodEnd,
        freq: 'weekly',
        byweekday: [this.getWeekdayByEasterDay(event.selectedEasterDay!)],
      };
    } else {
      switch (event.renum) {
        case Renum.NONE:
          return {
            title: event.title,
            ...(this.getDuration(event)),
            rrule: {
              // #1000: az egyszeri alkalom a saját napján van, nem az időszak elején.
              dtstart: DateTimeUtil.getIsoString(event.start),
              freq: 'daily',
              count: 1,
            },
            ...(ScriptUtil.isNotNull(event.exdate) && {exdate: event.exdate}),
            extendedProps: {
              massId: massId
            }
          };
        case Renum.EVERY_WEEK:
          rrule = {
            dtstart: dtstart,
            until: periodEnd,
            freq: 'weekly',
            byweekday: event.selectedDays,
          };
          break;
        case Renum.FIRST_WEEK:
        case Renum.SECOND_WEEK:
        case Renum.THIRD_WEEK:
        case Renum.FOURTH_WEEK:
        case Renum.FIFTH_WEEK:
          rrule = {
            dtstart: dtstart,
            until: periodEnd,
            freq: 'monthly',
            bysetpos: this.bysetpos(event.renum),
            byweekday: event.selectedDays,
          };
          break;
        case Renum.LAST_DAY_OF_MONTH:
          rrule = {
            dtstart: dtstart,
            until: periodEnd,
            freq: 'monthly',
            bysetpos: -1,
            byweekday: event.selectedDays,
          };
          break;
        case Renum.ODD_WEEK:
        case Renum.EVEN_WEEK:
          rrule = {
            dtstart: dtstart,
            until: periodEnd,
            freq: 'weekly',
            byweekno: event.renum == Renum.ODD_WEEK ? this.oddWeeks : this.evenWeeks,
            byweekday: event.selectedDays,
          };
          break;
        case Renum.YEARLY:
          // For YEARLY we will treat it as a single yearly occurrence (count=1)
          rrule = {
            dtstart: dtstart,
            freq: 'yearly',
            count: 1
          };
          break;
      }
    }

    return {
      title: event.title,
      ...this.getDuration(event),
      rrule: rrule,
      ...(ScriptUtil.isNotNull(event.exdate) && {exdate: event.exdate}),
      extendedProps: {
        massId: massId,
        massTitleCategory: MassUtil.getCategoryByTitle(event.title, translate)
      },
      color:event.period?.color
    };
  }

  public static massToDialogEvent(mass: Mass): DialogEvent {
    const renum: Renum = MassUtil.getRenumByMass(mass);
    return {
      period: null,
      rite: mass.rite,
      types: mass.types ? mass.types : [],
      title: mass.title,
      start: new Date(mass.startDate),
      duration: mass.duration ? mass.duration : {hours: 1},
      language: this.languageCodes(mass.lang),
      renum: renum,
      selectedDays: mass.rrule && mass.rrule.byweekday ? mass.rrule.byweekday : [],
      comment: mass.comment ? mass.comment : '',
      editOne: false,
      exdate: mass.exdate,
      experiod: mass.experiod,
      // #428: a kézi kivétel-időszakok visszatöltése a dialógus multiselectjébe
      manualExperiod: mass.manualExperiod,
      // #431: a saját helyszín visszatöltése a szerkesztőbe
      locationLat: mass.locationLat ?? null,
      locationLon: mass.locationLon ?? null,
      locationName: mass.locationName ?? null,
      // #921: a hiányzó kulcs hiányzó marad — l. createMass.
      ...(mass.celebrant !== undefined && {celebrant: mass.celebrant}),
      /*
       * #506: a mise SAJÁT templomát is vissza kell adni.
       *
       * Enélkül a „Melyik templomban?" választó a lista első elemére esett vissza, és
       * mentéskor a mise NÉMÁN átkerült oda. Család módban ez adatvesztés: egy fília
       * miséjét a plébánia felől megnyitva a plébániához íródott volna.
       * (borazslo: „ott »Bicsérd« szerepel, nem a helyes templom".)
       */
      churchId: mass.churchId
    };
  }

  public static massToDialogEventEditOne(mass: Mass, start: Date): DialogEvent {
    const dialogEvent = this.massToDialogEvent(mass);
    dialogEvent.editOne = true;
    dialogEvent.start = new Date(start);
    dialogEvent.selectedDays = [];
    dialogEvent.renum = Renum.NONE;
    dialogEvent.period = null;
    dialogEvent.exdate = null;
    dialogEvent.experiod = null;
    // #428: egy konkrét alkalom szerkesztése leválik a sorozat kézi kizárásairól
    dialogEvent.manualExperiod = null;
    return dialogEvent;
  }

  private static bysetpos(renum: Renum): number {
    switch (renum) {
      case Renum.FIRST_WEEK: return 1;
      case Renum.SECOND_WEEK: return 2;
      case Renum.THIRD_WEEK: return 3;
      case Renum.FOURTH_WEEK: return 4;
      case Renum.FIFTH_WEEK: return 5;
      default: return 0;
    }
  }

  public static renumByPos(bysetpos: number): Renum | null {
    switch (bysetpos) {
      case -1: return Renum.LAST_DAY_OF_MONTH;
      case 1: return Renum.FIRST_WEEK;
      case 2: return  Renum.SECOND_WEEK;
      case 3: return  Renum.THIRD_WEEK;
      case 4: return  Renum.FOURTH_WEEK;
      case 5: return  Renum.FIFTH_WEEK;
      default: return null;
    }
  }

  public static christmasDayByMonthday(bymonthday: number[]): ChristmasDay | null {
    if (bymonthday.length !== 1) {
      return null;
    }

    switch (bymonthday[0]) {
      case 24: return ChristmasDay.DEC_24;
      case 25: return ChristmasDay.DEC_25;
      case 26: return ChristmasDay.DEC_26;
      default: return null;
    }
  }

  private static getSimpleTitleByRite(rite: Rite): string {
    const riteDef = RITE_DEFINITIONS.find(r => r.key === rite);
    const simpleTitle = riteDef?.simpleTitle ?? "HOLY_MASS";
    return `MASS_TITLE.${simpleTitle}`;
  }

  public static getSimpleTitle4Church(church: Church): string {
    return this.getSimpleTitleByRite(church.rite);
  }

  public static getTitles(rite: Rite): string[] {
    // Az adatok a centralizált MASS_DEFINITIONS_DATA-ból származnak
    return MassDefinitionsHelper.getTitleKeysByRite(rite);
  }

  /**
   * Kategória alapján szűrt title-k listája
   */
  public static getTitlesByCategory(category: MassTitleCategory): string[] {
    return MassTitleCategoryConfig.CATEGORY_TITLES[category];
  }

  /**
   * Az összes lehetséges kategória
   */
  public static getAllCategories(): MassTitleCategory[] {
    return MassTitleCategoryConfig.getAllCategories();
  }

  /**
   * Kategória lekérése title alapján
   */
  public static getCategoryByTitle(title: string, translate?: TranslateService): MassTitleCategory {
    return MassTitleCategoryConfig.getCategoryByTitle(title, translate);
  }

  /**
   * Szín lekérése kategória alapján
   */
  public static getColorByCategory(category: MassTitleCategory): string {
    return MassTitleCategoryConfig.getColorByCategory(category);
  }

  private static getDuration(event: DialogEvent) {
    if (event.duration !== null) {
      if (
        event.duration.hours !== undefined && event.duration.hours != 1 ||
        (event.duration.days !== undefined && event.duration.days != 0) ||
        (event.duration.minutes !== undefined && event.duration.minutes != 0)
      ) {
        return {duration: event.duration};
      }
    }
    return undefined;
  }

  public static generateTmpMassId(): number {
    return this.tmpEventIdCounter--;
  }

  /**
   * #334: egy mise több nyelvű is lehet (szlovák-latin, német-magyar). A backend a `lang`
   * mezőben vesszővel elválasztva tárolja őket ("sk,la"), hogy a meglévő, egynyelvű
   * adatok és a rájuk épülő keresés/export változatlanul működjön.
   *
   * Ismeretlen kódot eldobunk; ha semmi nem marad, magyarra esünk vissza — ez volt a
   * korábbi viselkedés is.
   */
  public static languageCodes(value: string | null | undefined): LanguageCode[] {
    const known = Object.values(LanguageCode) as string[];
    const codes = (value ?? '')
      .split(',')
      .map(part => part.trim())
      .filter(part => known.includes(part)) as LanguageCode[];

    const unique = Array.from(new Set(codes));
    return unique.length > 0 ? unique : [LanguageCode.HU];
  }

  /** A nyelvlista visszaalakítása a backend `lang` mezőjének formájára. */
  public static languageCodesToLang(codes: LanguageCode[] | null | undefined): string {
    const unique = Array.from(new Set(codes ?? []));
    return unique.length > 0 ? unique.join(',') : LanguageCode.HU;
  }

  /**
   * #431: van-e az alkalomnak SAJÁT helyszíne, a templomtól eltérő koordinátával?
   *
   * Fél koordináta nem helyszín: térképre sem lehet tenni, és a féligkész adatból
   * félrevezető jelzés lenne. A szerver ugyanezt a szabályt alkalmazza mentéskor.
   */
  public static hasOwnLocation(mass: Mass | null | undefined): boolean {
    return mass?.locationLat != null && mass?.locationLon != null;
  }

  /**
   * #431: mit írjunk a helyszín-jelre — a megadott nevet, ha van, egyébként a
   * koordinátát. Név nélkül is meg kell tudni különböztetni két szabadtéri alkalmat.
   */
  public static locationLabel(mass: Mass): string {
    const nev = (mass.locationName ?? '').trim();
    if (nev !== '') {
      return nev;
    }
    return `${Number(mass.locationLat).toFixed(5)}, ${Number(mass.locationLon).toFixed(5)}`;
  }

  /**
   * #431: OpenStreetMap-hivatkozás a helyszín koordinátáira (borazslo kérése).
   *
   * Az `mlat`/`mlon` teszi ki a jelölőt, a `#map=` pedig odazoomol — jelölő nélkül a
   * link csak egy térképkivágás lenne, ami pont a lényeget, a PONTOT hagyja el.
   */
  public static locationOsmUrl(mass: Mass): string {
    const lat = Number(mass.locationLat).toFixed(6);
    const lon = Number(mass.locationLon).toFixed(6);
    return `https://www.openstreetmap.org/?mlat=${lat}&mlon=${lon}#map=17/${lat}/${lon}`;
  }

  /**
   * #506: mit írjunk a naptárban a ROKON templomok eseményei elé?
   *
   * borazslo szabálya: „gyakran jobb a település nevét kiírni mint a templomét".
   * Igaza van — egy plébánia fíliái jellemzően különböző falvakban vannak, és a
   * hívőnek a falu mond valamit, nem a titulus. De ha KÉT misézőhely is ugyanabban a
   * faluban van, a falunév már nem különböztet meg.
   *
   *   - a szerkesztett templom:                       nincs előtag
   *   - azonos településen másik misézőhely:          a templom neve
   *   - másik település, ott EGY érintett hely:       a település neve
   *   - másik település, ott TÖBB érintett hely:      település + templom neve
   *
   * A számolás az ÉRINTETT (családban lévő) helyekre megy, nem a település összes
   * templomára: a naptárban is csak ezek jelennek meg, tehát csak ezeket kell
   * megkülönböztetni.
   *
   * A szerkesztett templom szándékosan kimarad a térképből, hogy az egy-templomos
   * szerkesztő címei bitre ugyanazok maradjanak, mint eddig.
   */
  public static familyCalendarLabels(family: ChurchFamilyMember[]): Map<number, string> {
    const sajatVaros = (family.find(tag => tag.isCurrent)?.city ?? '').trim();

    const helyekVarosonkent = new Map<string, number>();
    for (const tag of family) {
      const varos = (tag.city ?? '').trim();
      helyekVarosonkent.set(varos, (helyekVarosonkent.get(varos) ?? 0) + 1);
    }

    const cimkek = new Map<number, string>();
    for (const tag of family) {
      if (tag.isCurrent) {
        continue;
      }
      const varos = (tag.city ?? '').trim();

      // Település nélkül (hiányzó határlánc) a templomnév az egyetlen fogódzó.
      if (varos === '' || varos === sajatVaros) {
        cimkek.set(tag.id, tag.name);
        continue;
      }

      cimkek.set(tag.id, (helyekVarosonkent.get(varos) ?? 0) > 1
        ? `${varos}, ${tag.name}`
        : varos);
    }

    return cimkek;
  }

  /**
   * #506: a szerkesztő „Melyik templomban?" választójának feliratai.
   *
   * Itt SZÁNDÉKOSAN nem a naptár rövidítő szabálya megy, hanem mindig település +
   * templomnév. A választó döntési pont: ha félreértjük, a mise rossz templomhoz
   * íródik. Egy rövidebb, de kétértelmű felirat itt drágább, mint a hosszabb.
   * (borazslo mindkettőt felajánlotta — ez a „fixen mindegyik település + templom
   * név" ága.)
   */
  public static familySelectorLabel(tag: ChurchFamilyMember): string {
    const varos = (tag.city ?? '').trim();
    return varos !== '' ? `${varos}, ${tag.name}` : tag.name;
  }

  public static getRenumByMass(mass: Mass): Renum {
    const rrule = mass.rrule;
    if (ScriptUtil.isNull(mass.rrule)) {
      return Renum.NONE;
    }

    if (rrule?.freq === 'yearly') {
      return Renum.YEARLY;
    }

    if (rrule?.freq === 'weekly') {
      if (rrule.byweekno && rrule.byweekno.length > 0) {
        // #957: paritást nézünk, nem a pontos listát. A migráció előtt mentett (…51) és az új
        // (…53) páratlan lista is ODD_WEEK; a dialógusból mentve már az új lista íródik.
        const isEven = rrule.byweekno.every(n => n % 2 === 0);
        const isOdd = rrule.byweekno.every(n => n % 2 === 1);
        if (isEven) {
          return Renum.EVEN_WEEK;
        }
        if (isOdd) {
          return Renum.ODD_WEEK;
        }
        console.error('se nem páros, se nem páratlan heteken ismétlődik...');
        alert('se nem páros, se nem páratlan heteken ismétlődik...');
      }
      return Renum.EVERY_WEEK;
    }

    if (rrule?.freq === 'monthly' && ScriptUtil.isNotNull(rrule.bysetpos)) {
      let renumByPos = MassUtil.renumByPos(rrule.bysetpos);
      if (renumByPos != null) {
        return renumByPos;
      }
      console.error('havi ismétlődés, de valami gond van');
      alert('havi ismétlődés, de valami gond van...');
    }

    return Renum.NONE;
  }

  private static generateExRule(currentRrule: RecurrenceRule, experiod: number[], generatedPeriods: GeneratedPeriod[]): RecurrenceRule[] {
    const exrule: RecurrenceRule[] = [];

    experiod.forEach(periodId => {
      const filteredPeriods = generatedPeriods.filter(gp => gp.periodId === periodId);
      filteredPeriods.forEach(fp => {
        exrule.push({
          dtstart: DateTimeUtil.getExRuleDateTime(fp.startDate, currentRrule.dtstart),
          until: fp.endDate,
          freq: "daily",
        });
      });
    });

    return exrule;
  }

  public static getChristmasDayByMass(mass: Mass): ChristmasDay | null {
    if (ScriptUtil.isNull(mass.rrule) || mass.rrule.bymonth !== 12 || ScriptUtil.isNull(mass.rrule.bymonthday) ||
        mass.rrule.bymonthday.length !== 1) {
      return null;
    }

    // #958: a régi miserendből átvett éjféli mise kezdése 24:00, a napja a megadott nap.
    // A 24:00 a következő nap 00:00-ja: a dialógus ideje is az lesz (a Date átfordítja),
    // így a napnak is a következőnek kell lennie. Enélkül a dec. 24. 24:00-ból „Szenteste
    // 00:00" lett, és újramentéskor a 23-áról 24-ére virradó éjjel íródott ki.
    const day = mass.rrule.bymonthday[0] + (DateTimeUtil.isHour24(mass.rrule.dtstart) ? 1 : 0);

    switch (day) {
      case 24: return ChristmasDay.DEC_24;
      case 25: return ChristmasDay.DEC_25;
      case 26: return ChristmasDay.DEC_26;
    }

    return null;
  }

  public static getEasterDayByMass(mass: Mass): EasterDay | null {
    if (ScriptUtil.isNull(mass.rrule) || ScriptUtil.isNull(mass.rrule.byweekday) || mass.rrule.byweekday.length !== 1) {
      return null;
    }

    const day = mass.rrule.byweekday[0];

    switch (day) {
      case Day.TH: return EasterDay.TH;
      case Day.FR: return EasterDay.FR;
      case Day.SA: return EasterDay.SA;
      case Day.SU: return EasterDay.SU;
      case Day.MO: return EasterDay.MO;
    }

    return null;
  }

  private static getWeekdayByEasterDay(selectedEasterDay: EasterDay): Day {
    switch (selectedEasterDay) {
      case EasterDay.TH: return Day.TH;
      case EasterDay.FR: return Day.FR;
      case EasterDay.SA: return Day.SA;
      case EasterDay.SU: return Day.SU;
      case EasterDay.MO: return Day.MO; 
    }
  }

  private static getWeekdayByChristmasDay(selectedChristmasDay: ChristmasDay): number {
    switch (selectedChristmasDay) {
      case ChristmasDay.DEC_24: return 24;
      case ChristmasDay.DEC_25: return 25;
      case ChristmasDay.DEC_26: return 26;
    }
  }
}
