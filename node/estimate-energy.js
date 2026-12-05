// Estimate the energy a USDT (TRC20) transfer needs, using TronWeb v6 triggerConstantContract.
// Dry run only: nothing is broadcast. The sender must hold enough USDT, otherwise the call reverts.
import { TronWeb } from 'tronweb';

const USDT = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t'; // USDT TRC20, mainnet

const tronWeb = new TronWeb({
  fullHost: 'https://api.trongrid.io',
  headers: process.env.TRONGRID_KEY ? { 'TRON-PRO-API-KEY': process.env.TRONGRID_KEY } : {},
});

const sender = process.env.SENDER_ADDRESS;
const to = process.env.RECIPIENT_ADDRESS;
const amountUnits = BigInt(process.env.USDT_AMOUNT_UNITS || '1000000'); // 6 decimals
if (!sender || !to) throw new Error('Set SENDER_ADDRESS and RECIPIENT_ADDRESS');

const { result, energy_used } = await tronWeb.transactionBuilder.triggerConstantContract(
  USDT,
  'transfer(address,uint256)',
  {},
  [
    { type: 'address', value: to },
    { type: 'uint256', value: amountUnits.toString() },
  ],
  sender
);

if (!result?.result) throw new Error('Simulation failed (does the sender hold enough USDT?)');
console.log({ energy_used });
console.log('Add a small safety margin, then quote/order that much energy (the API accepts 30000 to 4000000).');
