import {ComponentFixture, TestBed} from '@angular/core/testing';
import {provideHttpClient} from '@angular/common/http';
import {HttpTestingController, provideHttpClientTesting} from '@angular/common/http/testing';
import {provideTranslateService} from '@ngx-translate/core';
import {BehaviorSubject, of} from 'rxjs';

import {ChurchCalendarComponent} from './church-calendar.component';
import {EventViewerDialogComponent} from '../event-viewer-dialog/event-viewer-dialog.component';
import {AddFullEventDialogComponent} from '../add-full-event-dialog/add-full-event-dialog.component';
import {PeriodService} from '../../services/period.service';
import {SpinnerService} from '../../services/spinner.service';
import {MatSnackBarService} from '../../services/mat-snack-bar.service';
import {UserService} from '../../services/user.service';
import {EditConfirmationService} from '../../services/edit-confirmation.service';
import {Church} from '../../model/church';
import {Mass} from '../../model/mass';
import {DialogEvent} from '../../model/dialog-event';
import {GeneratedPeriod} from '../../model/generated-period';
import {Rite} from '../../enum/rites';
import {Day} from '../../enum/day';
import {DialogResponse} from '../../enum/dialog-response';
import {SuggestionUtil} from '../../util/suggestion-util';

/**
 * Az új, még el nem küldött misénél a kiürített mező kulcsa hiányzik. A változatlanság-őr
 * ezt nem vehette változatlannak, különben az újranyitás utáni törlés némán elveszett.
 */

const LISTABOL = 'a mise-listából';
const NAPTARBOL = 'a naptárból';

/** A szerkesztett mise időszaka: 2-es súlyú, tehát a kisebb súlyúak miséiből kizárja magát. */
const IDOSZAK = 10;
/** Kisebb súlyú időszak. */
const ALAP_IDOSZAK = 11;

const templom: Church = {id: 1, name: 'Teszt templom', rite: Rite.ROMAN_CATHOLIC, timeZone: 'Europe/Budapest', masses: []};

const idoszak: GeneratedPeriod = {
  id: 5, periodId: IDOSZAK, name: 'Nyári időszak', weight: 2, startDate: '2027-01-01', endDate: '2027-12-31', color: '#ccc',
};

/** A szerver alakja (`CalModel::toArray`): minden oszlop kulcsa ott van, a NULL is. */
function taroltMise(mezok: Partial<Mass> = {}): Mass {
  return {
    id: 42, churchId: 1, externalCalendarId: null, periodId: IDOSZAK, title: 'Szentmise', types: [],
    rite: Rite.ROMAN_CATHOLIC, startDate: '2027-01-01T10:00:00', duration: {hours: 2},
    rrule: {dtstart: '2027-01-01T10:00:00', until: '2027-12-31', freq: 'weekly', byweekday: [Day.SU]},
    experiod: [7], manualExperiod: [13], exdate: ['2027-03-14T10:00:00'], lang: 'hu', comment: '',
    locationLat: 46.18, locationLon: 20.03, locationName: 'Röszkei puszta', imported: false,
    ...mezok,
  } as Mass;
}

/** Ugyanez kitöltetlen mezőkkel, ahogy a legtöbb mise áll az adatbázisban. */
function uresMise(): Mass {
  return taroltMise({
    duration: null, experiod: null, manualExperiod: null, exdate: null,
    locationLat: null, locationLon: null, locationName: null,
  });
}

describe('Még el nem küldött új mise mezőjének kiürítése (#1030)', () => {

  let fixture: ComponentFixture<ChurchCalendarComponent>;
  let component: ChurchCalendarComponent;
  let http: HttpTestingController;
  let snackBar: jasmine.SpyObj<MatSnackBarService>;

  beforeEach(async () => {
    const periodService = jasmine.createSpyObj(
      'PeriodService',
      ['getPeriodNameById', 'getPeriodNamesByIds', 'getGeneratedPeriodsByPeriodId', 'getGeneratedPeriodsByPeriodIds',
        'getPeriodById', 'getSpecialPeriodType', 'getCurrentGeneratedPeriodByPeriodId', 'isEasterPeriod',
        'isChristmasPeriod'],
      {periods$: new BehaviorSubject<any[]>([]), generatedPeriods$: new BehaviorSubject<any[]>([])},
    );
    periodService.getGeneratedPeriodsByPeriodId.and.returnValue([]);
    periodService.getGeneratedPeriodsByPeriodIds.and.returnValue([]);
    periodService.getPeriodById.and.callFake((id: number) => ({id, weight: id === IDOSZAK ? 2 : 1, name: 'p' + id}));
    periodService.getCurrentGeneratedPeriodByPeriodId.and.returnValue(idoszak);
    periodService.getSpecialPeriodType.and.returnValue(null);
    // Van húsvéti és karácsonyi mise: a mentés nem kérdez vissza.
    periodService.isEasterPeriod.and.returnValue(true);
    periodService.isChristmasPeriod.and.returnValue(true);

    await TestBed.configureTestingModule({
      imports: [ChurchCalendarComponent],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideTranslateService(),
        SpinnerService,
        {provide: PeriodService, useValue: periodService},
        {provide: MatSnackBarService, useValue: jasmine.createSpyObj('MatSnackBarService', ['error', 'success', 'warning'])},
        {provide: UserService, useValue: (() => {
          const spy = jasmine.createSpyObj('UserService', ['loadUser']);
          spy.loadUser.and.returnValue(of({uid: 0, name: '*vendeg*'}));
          return spy;
        })()},
        {provide: EditConfirmationService, useValue: jasmine.createSpyObj('EditConfirmationService', ['isConfirmed', 'confirm', 'getMessage'])},
      ],
    }).compileComponents();

    fixture = TestBed.createComponent(ChurchCalendarComponent);
    component = fixture.componentInstance;
    component.currentChurch = templom;
    component.masses = new Map();
    fixture.detectChanges();
    http = TestBed.inject(HttpTestingController);
    snackBar = TestBed.inject(MatSnackBarService) as jasmine.SpyObj<MatSnackBarService>;
  });

  /**
   * Egy meglévő mise szerkesztése: megnyitás, a felhasználó módosítása (vagy semmi), „Mentés".
   * A mise-lista „Szerkesztés"-e másolatot szerkeszt; a naptárban a misére kattintva, „Az
   * összes ismétlődés szerkesztése" gombbal a dialógus a tárolt misét kapja (#1026).
   */
  function szerkeszt(honnan: string, mise: Mass, modositas: (esemeny: DialogEvent) => void = () => {}): void {
    component.masses.set(mise.id, mise);
    spyOn(component.dialog, 'open').and.callFake(((komponens: unknown, beallitas: {data: {event: DialogEvent}}) => {
      if (komponens === EventViewerDialogComponent) {
        return {afterClosed: () => of(DialogResponse.EVENT_VIEWER_EDIT_ALL)};
      }
      if (komponens === AddFullEventDialogComponent) {
        modositas(beallitas.data.event);
        return {afterClosed: () => of(DialogResponse.SAVE)};
      }
      // a kizárásról tájékoztató ablak
      return {afterClosed: () => of(undefined)};
    }) as any);

    if (honnan === LISTABOL) {
      component.openMassFromList(mise);
    } else {
      component.selectedMassId = mise.id;
      component.openEventViewerDialog();
    }
  }

  /** @return a kérés törzse, ahogy a hálózatra megy */
  function kuldott(utvonal: string): any {
    const keres = http.expectOne(r => r.method === 'POST' && r.url.endsWith(utvonal));
    return JSON.parse(keres.request.serializeBody() as string);
  }


  /** Új, még el nem küldött mise egy kitöltött mezővel. */
  function pendingNew(mezok: Partial<Mass>): Mass {
    const {externalCalendarId, experiod, imported, ...m} = taroltMise({
      id: -900, duration: undefined, manualExperiod: undefined, exdate: undefined,
      locationLat: undefined, locationLon: undefined, locationName: undefined, ...mezok}) as any;
    for (const k of Object.keys(m)) { if (m[k] === undefined) delete m[k]; }
    return m as Mass;
  }
  function reopen(mise: Mass, mod: (e: DialogEvent) => void): any {
    component.changes.set(mise.id, mise);
    szerkeszt(LISTABOL, mise, mod);
    component.masses.delete(mise.id);
    component.onSendToApprove();
    return kuldott('suggestions/church/1').suggestions[0].changes;
  }
  it('a két órás hossz egy órára állítható', () => {
    const c = reopen(pendingNew({duration: {hours: 2}}), e => { e.duration = {hours: 1}; });
    expect(c.duration ?? null).toBeNull();
  });
  it('a saját helyszín törölhető', () => {
    const c = reopen(pendingNew({locationLat: 46, locationLon: 20, locationName: 'x'}), e => { e.locationLat = null; e.locationLon = null; e.locationName = null; });
    expect(c.locationLat ?? null).toBeNull();
  });
  it('az utolsó kizárt nap törölhető', () => {
    const c = reopen(pendingNew({exdate: ['2027-03-14T10:00:00']}), e => { e.exdate = null; });
    expect(c.exdate ?? null).toBeNull();
  });
  it('a kézi időszak-kizárás törölhető', () => {
    const c = reopen(pendingNew({manualExperiod: [13]}), e => { e.manualExperiod = null; });
    expect(c.manualExperiod ?? null).toBeNull();
  });
});
