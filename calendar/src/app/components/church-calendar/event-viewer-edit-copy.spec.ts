import {ComponentFixture, TestBed} from '@angular/core/testing';
import {provideHttpClient} from '@angular/common/http';
import {HttpTestingController, provideHttpClientTesting} from '@angular/common/http/testing';
import {provideTranslateService} from '@ngx-translate/core';
import {BehaviorSubject, of} from 'rxjs';

import {ChurchCalendarComponent} from './church-calendar.component';
import {EventViewerDialogComponent} from '../event-viewer-dialog/event-viewer-dialog.component';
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

/**
 * #1026: a szerkesztő a mise másolatát kapja, akkor is, ha a naptárban a misére kattintva
 * nyílik meg.
 *
 * A dialógus két mezőt helyben ír: a hossz órái `ngModel`-lel a `duration` objektumba
 * kerülnek, az új kivett alkalom `push`-sal az `exdate` tömbbe. Ha a szerkesztő a tárolt
 * misét kapja, az már a mentés előtt megváltozik: a javaslat a már átírt misével hasonlít,
 * és üres lesz; az egy alkalom új hossza a sorozatra is átmegy; a „Mégsem" után is ott marad.
 * Itt a valódi kérést nézzük, ahogy a HttpClient elküldi.
 */

const templom: Church = {id: 1, name: 'Teszt templom', rite: Rite.ROMAN_CATHOLIC, timeZone: 'Europe/Budapest', masses: []};

const idoszak: GeneratedPeriod = {
  id: 5, periodId: 10, name: 'Egész évben', weight: 1, startDate: '2027-01-01', endDate: '2027-12-31', color: '#ccc',
};

/** Heti vasárnapi mise, 2 óra, egy kivett alkalommal, a szerver alakjában (`CalModel::toArray`). */
function taroltMise(mezok: Partial<Mass> = {}): Mass {
  return {
    id: 42, churchId: 1, externalCalendarId: null, periodId: 10, title: 'Szentmise', types: [],
    rite: Rite.ROMAN_CATHOLIC, startDate: '2027-01-01T10:00:00', duration: {hours: 2},
    rrule: {dtstart: '2027-01-01T10:00:00', until: '2027-12-31', freq: 'weekly', byweekday: [Day.SU]},
    experiod: null, manualExperiod: null, exdate: ['2027-03-14T10:00:00'], lang: 'hu', comment: '',
    locationLat: null, locationLon: null, locationName: null, imported: false,
    ...mezok,
  } as Mass;
}

/** A naptárban kattintott alkalom. */
const ALKALOM = '2027-03-21T10:00:00';

/** Az órák mezője (`ngModel`) a meglévő `duration` objektumba ír. */
const haromOra = (e: DialogEvent) => { e.duration.hours = 3; };

/** `addExceptionDate()`: a meglévő tömbbe tesz, és rendez; másodperc nélkül írja. */
const kivesz = (e: DialogEvent) => {
  if (!e.exdate) {
    e.exdate = [];
  }
  e.exdate.push('2027-03-28T10:00');
  e.exdate.sort();
};

describe('#1026: a szerkesztő a mise másolatán dolgozik', () => {

  let fixture: ComponentFixture<ChurchCalendarComponent>;
  let component: ChurchCalendarComponent;
  let http: HttpTestingController;

  beforeEach(async () => {
    const periodService = jasmine.createSpyObj(
      'PeriodService',
      ['getPeriodNameById', 'getGeneratedPeriodsByPeriodId', 'getPeriodById', 'getSpecialPeriodType',
        'getCurrentGeneratedPeriodByPeriodId', 'isEasterPeriod', 'isChristmasPeriod'],
      {periods$: new BehaviorSubject<any[]>([]), generatedPeriods$: new BehaviorSubject<any[]>([])},
    );
    periodService.getGeneratedPeriodsByPeriodId.and.returnValue([]);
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

    const mise = taroltMise();
    component.masses = new Map([[mise.id, mise]]);
  });

  /**
   * A szerkesztő dialógusa: a felhasználó `modositas`-t végez a modellen, majd `zaras`-sal
   * zárja (mentés, vagy „Mégsem": üres eredmény). Az eseménynéző a `gomb`-bal zárul.
   */
  function dialogus(modositas: (e: DialogEvent) => void, zaras?: DialogResponse, gomb?: DialogResponse): void {
    spyOn(component.dialog, 'open').and.callFake(((komponens: unknown, beallitas: {data: {event: DialogEvent}}) => {
      if (komponens === EventViewerDialogComponent) {
        return {afterClosed: () => of(gomb)};
      }
      modositas(beallitas.data.event);
      return {afterClosed: () => of(zaras)};
    }) as any);
  }

  /** Kattintás a naptárban a mise `ALKALOM`-ra eső alkalmára, majd a `gomb` az eseménynézőben. */
  function naptarbol(gomb: DialogResponse, modositas: (e: DialogEvent) => void, zaras?: DialogResponse): void {
    dialogus(modositas, zaras, gomb);
    component.selectedMassId = 42;
    component.selectedEventStart = new Date(ALKALOM);
    component.openEventViewerDialog();
  }

  /** @return a kérés törzse, ahogy a hálózatra megy */
  function kuldott(utvonal: string): any {
    const keres = http.expectOne(r => r.method === 'POST' && r.url.endsWith(utvonal));
    return JSON.parse(keres.request.serializeBody() as string);
  }

  describe('javaslat, „Az összes ismétlődés szerkesztése"', () => {

    it('az új hossz bekerül a javaslatba', () => {
      naptarbol(DialogResponse.EVENT_VIEWER_EDIT_ALL, haromOra, DialogResponse.SAVE);

      component.onSendToApprove();

      const javaslat = kuldott('suggestions/church/1').suggestions[0];
      expect(javaslat.massState).toBe('MODIFIED');
      expect(javaslat.changes.duration).toEqual({hours: 3});
    });

    it('az új kivett alkalom bekerül a javaslatba', () => {
      naptarbol(DialogResponse.EVENT_VIEWER_EDIT_ALL, kivesz, DialogResponse.SAVE);

      component.onSendToApprove();

      const javaslat = kuldott('suggestions/church/1').suggestions[0];
      expect(javaslat.massState).toBe('MODIFIED');
      expect(javaslat.changes.exdate).toEqual(['2027-03-14T10:00:00', '2027-03-28T10:00']);
    });
  });

  describe('közvetlen mentés', () => {

    it('„Ennek az egy alkalomnak a szerkesztése": az új hossz csak az egy alkalomé', () => {
      naptarbol(DialogResponse.EVENT_VIEWER_EDIT_ONE, haromOra, DialogResponse.SAVE);

      component.onSaveCalendar();

      const misek: any[] = kuldott('masses/1').masses;
      const sorozat = misek.find(m => m.id === 42);
      const egyAlkalom = misek.find(m => m.id < 0);
      expect(sorozat?.duration).toEqual({hours: 2});
      expect(sorozat?.exdate).toEqual(['2027-03-14T10:00:00', ALKALOM]);
      expect(egyAlkalom?.startDate).toBe(ALKALOM);
      expect(egyAlkalom?.duration).toEqual({hours: 3});
    });

    it('„Az összes ismétlődés szerkesztése": a módosítás megy, a tárolt mise a válaszig a régi', () => {
      naptarbol(DialogResponse.EVENT_VIEWER_EDIT_ALL, e => { haromOra(e); kivesz(e); }, DialogResponse.SAVE);

      component.onSaveCalendar();

      const mise = (kuldott('masses/1').masses as any[]).find(m => m.id === 42);
      expect(mise?.duration).toEqual({hours: 3});
      expect(mise?.exdate).toEqual(['2027-03-14T10:00:00', '2027-03-28T10:00']);
      expect(component.masses.get(42)).toEqual(taroltMise());
    });
  });

  describe('Mégsem', () => {

    const gombok: [string, DialogResponse][] = [
      ['„Az összes ismétlődés szerkesztése"', DialogResponse.EVENT_VIEWER_EDIT_ALL],
      ['„Ennek az egy alkalomnak a szerkesztése"', DialogResponse.EVENT_VIEWER_EDIT_ONE],
    ];

    for (const [nev, gomb] of gombok) {
      it(`${nev} után a tárolt mise változatlan`, () => {
        naptarbol(gomb, e => { haromOra(e); kivesz(e); });

        expect(component.masses.get(42)).toEqual(taroltMise());
        expect(component.changes.size).toBe(0);
      });
    }

    /** A már szerkesztett, még nem mentett mise a `changes`-ben van: a szerkesztő azt is másolatként kapja. */
    it('a még nem mentett módosítás is változatlan marad', () => {
      component.changes.set(42, taroltMise({duration: {hours: 3}}));

      naptarbol(DialogResponse.EVENT_VIEWER_EDIT_ALL, e => { e.duration.hours = 4; kivesz(e); });

      expect(component.changes.get(42)).toEqual(taroltMise({duration: {hours: 3}}));
    });

    it('a mise-listából megnyitott, még nem mentett módosítás is változatlan marad', () => {
      component.changes.set(42, taroltMise({duration: {hours: 3}}));
      dialogus(e => { e.duration.hours = 4; kivesz(e); });

      component.openMassFromList(taroltMise());

      expect(component.changes.get(42)).toEqual(taroltMise({duration: {hours: 3}}));
    });
  });
});
